<?php

namespace App\Services;

use App\Contracts\Repositories\RegistrationRepositoryInterface;
use App\Contracts\Services\SanctionProgressServiceInterface;
use App\Contracts\Services\SanctionServiceInterface;
use App\Core\Classes\ListQuery;
use App\Core\Classes\MatchSanctionFlags;
use App\Core\Enum\MatchStatus;
use App\Core\Enum\Message;
use App\Core\Enum\RegistrationStatus;
use App\Core\Enum\RosterStatus;
use App\Core\Enum\SanctionDuration;
use App\Core\Enum\SanctionOrigin;
use App\Core\Enum\SanctionStatus;
use App\Core\Enum\TournamentStatus;
use App\Data\Sanctions\SanctionData;
use App\Exceptions\CustomErrorException;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\PlayoffTie;
use App\Models\Registration;
use App\Models\Roster;
use App\Models\Sanction;
use App\Models\Tournament;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class SanctionService implements SanctionServiceInterface
{
    public function __construct(
        protected SanctionProgressServiceInterface $progress,
        protected RegistrationRepositoryInterface $registrationRepository,
    ) {}

    public function paginate(Tournament $tournament, ListQuery $query, bool $history, ?int $registrationId, ?SanctionOrigin $origin, ?string $search): LengthAwarePaginator
    {
        $page = $query->paginate(Sanction::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', $history ? '!=' : '=', SanctionStatus::ACTIVE)
            ->when($registrationId !== null, fn (Builder $sanctions) => $sanctions->where('registration_id', $registrationId))
            ->when($origin !== null, fn (Builder $sanctions) => $sanctions->where('origin', $origin))
            ->when($search !== null, fn (Builder $sanctions) => $sanctions->whereHas('player.user', fn (Builder $user) => $user
                ->where(fn (Builder $group) => $group
                    ->where('first_name', 'LIKE', "%{$search}%")
                    ->orWhere('last_name', 'LIKE', "%{$search}%")
                    ->orWhere('user_code', 'LIKE', "%{$search}%")
                    ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$search}%"]))))
            ->orderByDesc('id'));

        $this->loadDetail($page->getCollection());

        return $page;
    }

    public function sanctionablePlayers(Tournament $tournament, GameMatch $match): array
    {
        $flags = $this->assertCanSanction($tournament, $match);
        $match->loadMissing(['home.team', 'away.team']);
        $teams = [];

        foreach ([$match->home, $match->away] as $registration) {
            if ($registration === null) {
                continue;
            }

            $canPlay = $flags->isCompeting($registration->id);
            $teams[] = [
                'registration_id' => $registration->id,
                'team_name' => (string) $registration->team?->name,
                'logo_url' => $registration->team?->logoUrl(),
                'can_play' => $canPlay,
                'players' => $canPlay ? $this->playersOf($registration) : [],
            ];
        }

        return $teams;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function playersOf(Registration $registration): array
    {
        $rows = $this->activeRoster([$registration->id])->with('player.user')->orderBy('jersey_number')->orderBy('id')->get();
        $active = Sanction::query()
            ->where('tournament_id', $registration->tournament_id)
            ->where('status', SanctionStatus::ACTIVE)
            ->whereIn('player_id', $rows->pluck('player_id'))
            ->get(['player_id', 'duration_type'])
            ->groupBy('player_id');

        return array_values($rows->map(function (Roster $row) use ($active): array {
            $user = $row->player?->user;
            $sanctions = $active->get($row->player_id);

            return [
                'id' => (int) $row->player_id,
                'name' => trim("{$user?->first_name} {$user?->last_name}"),
                'user_code' => $user?->user_code,
                'photo_url' => $user?->photo_url,
                'jersey_number' => $row->jersey_number,
                'suspension' => match (true) {
                    $sanctions === null => null,
                    $sanctions->contains('duration_type', SanctionDuration::TOURNAMENT) => 'tournament',
                    default => 'active',
                },
            ];
        })->all());
    }

    /**
     * Jugadores que pueden ser sancionados: en la plantilla activa y con la cuenta sin eliminar.
     *
     * @param  list<int>  $registrationIds
     * @return Builder<Roster>
     */
    private function activeRoster(array $registrationIds): Builder
    {
        return Roster::query()
            ->whereIn('registration_id', $registrationIds)
            ->where('status', RosterStatus::ACTIVE)
            ->whereHas('player.user', fn (Builder $user) => $user->whereNull('deleted_at'));
    }

    public function create(Tournament $tournament, GameMatch $match, int $playerId, SanctionData $data, User $actor): Sanction
    {
        $sanction = DB::transaction(function () use ($tournament, $match, $playerId, $data, $actor): Sanction {
            // Con el torneo bloqueado no se finaliza mientras se sanciona.
            $locked = $this->registrationRepository->lockTournament($tournament->id);
            $flags = $this->assertCanSanction($locked, $match->refresh());

            $roster = $this->activeRoster(array_values(array_filter([$match->home_registration_id, $match->away_registration_id])))
                ->where('player_id', $playerId)
                ->first() ?? $this->fail(Message::SANCTION_PLAYER_NOT_IN_MATCH);

            if (! $flags->isCompeting((int) $roster->registration_id)) {
                $this->fail(Message::SANCTION_TEAM_OUT);
            }

            if ($this->lockActive($playerId, $locked->id)->contains('duration_type', SanctionDuration::TOURNAMENT)) {
                $this->fail(Message::SANCTION_PLAYER_SUSPENDED_TOURNAMENT);
            }

            $sanction = new Sanction;
            $sanction->forceFill([
                'player_id' => $playerId,
                'tournament_id' => $locked->id,
                'registration_id' => $roster->registration_id,
                'match_id' => $match->id,
                'origin' => SanctionOrigin::LEAGUE,
                'status' => SanctionStatus::ACTIVE,
                'created_by_user_id' => $actor->id,
            ] + $this->durationAttributes($data))->save();

            $this->progress->settle($playerId, $locked->id);

            return $sanction->refresh();
        });

        return $this->withDetail($sanction);
    }

    public function update(Tournament $tournament, Sanction $sanction, SanctionData $data): Sanction
    {
        $sanction = DB::transaction(function () use ($tournament, $sanction, $data): Sanction {
            $sanction = $this->lockEditable($tournament, $sanction);
            $served = $sanction->servedMatches()->count();
            $attributes = $this->durationAttributes($data);

            if ($data->duration_type === SanctionDuration::MATCHES && $data->matches < $served) {
                throw ValidationException::withMessages(['matches' => Message::getMessageSanctionBelowServed($served)]);
            }

            if ($data->duration_type === SanctionDuration::MONTHS && ! $sanction->isWaiting()) {
                $startsOn = $sanction->duration_type === SanctionDuration::MONTHS && $sanction->starts_on !== null
                    ? $sanction->starts_on
                    : CarbonImmutable::today();

                if ($startsOn->addMonthsNoOverflow((int) $data->months)->lessThan(CarbonImmutable::today())) {
                    throw ValidationException::withMessages(['months' => Message::SANCTION_MONTHS_IN_PAST]);
                }

                $attributes['starts_on'] = $startsOn;
            }

            $sanction->forceFill($attributes)->save();

            // Igual a los cumplidos: termina hoy y la siguiente empieza.
            if ($data->duration_type === SanctionDuration::MATCHES && $data->matches === $served) {
                $this->progress->startNextToday($sanction);
            }

            $this->progress->settle($sanction->player_id, $tournament->id);

            return $sanction->refresh();
        });

        return $this->withDetail($sanction);
    }

    public function lift(Tournament $tournament, Sanction $sanction, string $reason, User $actor): Sanction
    {
        $sanction = DB::transaction(function () use ($tournament, $sanction, $reason, $actor): Sanction {
            $sanction = $this->lockEditable($tournament, $sanction);
            $this->progress->startNextToday($sanction);
            $sanction->forceFill([
                'status' => SanctionStatus::LIFTED,
                'lifted_by_user_id' => $actor->id,
                'lift_reason' => $reason,
                'closed_at' => now(),
            ])->save();
            $this->progress->settle($sanction->player_id, $tournament->id);

            return $sanction->refresh();
        });

        return $this->withDetail($sanction);
    }

    public function matchFlags(Tournament $tournament): MatchSanctionFlags
    {
        $counts = [];

        foreach (Sanction::query()
            ->where('tournament_id', $tournament->id)
            ->where('status', '!=', SanctionStatus::LIFTED)
            ->whereNotNull('match_id')
            ->get(['match_id']) as $sanction) {
            $counts[(int) $sanction->match_id] = ($counts[(int) $sanction->match_id] ?? 0) + 1;
        }

        return new MatchSanctionFlags($this->competing($tournament), $counts);
    }

    /**
     * Inscripciones que siguen en competencia: en curso, las que no están dadas de baja; en liguilla, las que tienen un
     * cruce sin ganador.
     *
     * @return list<int>
     */
    private function competing(Tournament $tournament): array
    {
        if (! in_array($tournament->status, [TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS], true)) {
            return [];
        }

        $registrations = Registration::query()->where('tournament_id', $tournament->id)->where('status', '!=', RegistrationStatus::WITHDRAWN);

        if ($tournament->status === TournamentStatus::PLAYOFFS) {
            $open = PlayoffTie::query()
                ->whereNull('winner_registration_id')
                ->whereHas('group', fn (Builder $group) => $group->where('tournament_id', $tournament->id))
                ->get(['registration_a_id', 'registration_b_id'])
                ->flatMap(fn (PlayoffTie $tie) => [$tie->registration_a_id, $tie->registration_b_id])
                ->filter();
            $registrations->whereKey($open->unique()->values()->all());
        }

        return array_values(array_map(fn (Registration $registration) => $registration->id, $registrations->get(['id'])->all()));
    }

    /**
     * @throws CustomErrorException
     */
    private function assertCanSanction(Tournament $tournament, GameMatch $match): MatchSanctionFlags
    {
        if ($tournament->status === TournamentStatus::FINISHED) {
            $this->fail(Message::SANCTION_TOURNAMENT_FINISHED);
        }

        if ($match->status !== MatchStatus::PLAYED) {
            $this->fail(Message::SANCTION_MATCH_NOT_PLAYED);
        }

        $flags = $this->matchFlags($tournament);

        if (! $flags->canSanction($match)) {
            $this->fail(Message::SANCTION_TEAMS_OUT);
        }

        return $flags;
    }

    /**
     * La sanción con las del jugador bloqueadas y al día, si todavía se puede cambiar.
     *
     * @throws CustomErrorException
     */
    private function lockEditable(Tournament $tournament, Sanction $sanction): Sanction
    {
        if ($this->registrationRepository->lockTournament($tournament->id)->status === TournamentStatus::FINISHED) {
            $this->fail(Message::SANCTION_TOURNAMENT_FINISHED);
        }

        $this->progress->settle($sanction->player_id, $tournament->id);

        return $this->lockActive($sanction->player_id, $tournament->id)->firstWhere('id', $sanction->id)
            ?? $this->fail(Message::SANCTION_NOT_ACTIVE);
    }

    /**
     * @return Collection<int, Sanction>
     */
    private function lockActive(int $playerId, int $tournamentId): Collection
    {
        Player::query()->withTrashed()->whereKey($playerId)->lockForUpdate()->first(['id']);

        return Sanction::query()
            ->where('player_id', $playerId)
            ->where('tournament_id', $tournamentId)
            ->where('status', SanctionStatus::ACTIVE)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function durationAttributes(SanctionData $data): array
    {
        return [
            'duration_type' => $data->duration_type,
            'suspension_matches' => $data->duration_type === SanctionDuration::MATCHES ? (int) $data->matches : 0,
            'suspension_months' => $data->duration_type === SanctionDuration::MONTHS ? $data->months : null,
            'reason' => $data->reason,
        ];
    }

    private function withDetail(Sanction $sanction): Sanction
    {
        $this->loadDetail(new Collection([$sanction]));

        return $sanction;
    }

    /**
     * Lo que muestra el listado: jugador, equipo y dorsal con los que se le sancionó, partido, cumplidos y si tiene otra
     * sanción activa.
     *
     * @param  \Illuminate\Support\Collection<int, Sanction>  $sanctions
     */
    private function loadDetail(\Illuminate\Support\Collection $sanctions): void
    {
        $sanctions = new Collection($sanctions->all());

        if ($sanctions->isEmpty()) {
            return;
        }

        $sanctions->load([
            'player.user',
            // El equipo de la plantilla: si la inscripción pasó a otro equipo, la sanción conserva el suyo.
            'player.rosters' => fn ($rosters) => $rosters->whereIn('registration_id', $sanctions->pluck('registration_id')->filter()->unique())->with('team')->orderByDesc('id'),
            'registration.team',
            'match.home.team',
            'match.away.team',
        ])->loadCount('servedMatches');

        $active = Sanction::query()
            ->whereIn('player_id', $sanctions->pluck('player_id'))
            ->whereIn('tournament_id', $sanctions->pluck('tournament_id')->unique())
            ->where('status', SanctionStatus::ACTIVE)
            ->pluck('player_id')
            ->countBy();

        foreach ($sanctions as $sanction) {
            $sanction->setAttribute('has_next', $sanction->status === SanctionStatus::ACTIVE && ! $sanction->isWaiting() && $active->get($sanction->player_id, 0) > 1);
        }
    }

    /**
     * @throws CustomErrorException
     */
    private function fail(string $message): never
    {
        throw new CustomErrorException($message, Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
