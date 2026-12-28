<?php

namespace App\Repositories;

use App\Contracts\Repositories\FeedRepositoryInterface;
use App\Core\Enum\LeagueStatus;
use App\Core\Enum\MatchPhase;
use App\Core\Enum\MatchStatus;
use App\Core\Enum\RosterStatus;
use App\Core\Enum\TournamentStatus;
use App\Models\GameMatch;
use App\Models\League;
use App\Models\Registration;
use App\Models\Tournament;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;
use stdClass;

class FeedRepository implements FeedRepositoryInterface
{
    /**
     * Lo que pide la tarjeta de Inicio: grupo o liguilla, árbitro, el cruce (para el global y el ganador) y cuántos
     * grupos de fase regular tiene el torneo (la píldora "Grupo A" solo sale si hay más de uno).
     *
     * @return array<array-key, (\Closure(Relation<*, *, *>): mixed)|string>
     */
    public static function matchRelations(): array
    {
        return [
            'tournament' => fn (Relation $tournament) => $tournament->withCount([
                'groups as regular_groups_count' => fn (Builder $group) => $group->where('type', 'regular_stage'),
            ]),
            'tournament.league',
            'field',
            'home.team',
            'away.team',
            'group',
            'referee',
            'tie.matches',
            'liveGoals',
        ];
    }

    public function relatedLeagueIds(User $user): array
    {
        $asPlayer = DB::table('rosters')
            ->join('players', 'players.id', '=', 'rosters.player_id')
            ->join('tournaments', 'tournaments.id', '=', 'rosters.tournament_id')
            ->where('players.user_id', $user->id)
            ->where('rosters.status', RosterStatus::ACTIVE->value)
            ->pluck('tournaments.league_id');
        $asManager = DB::table('teams')->where('manager_user_id', $user->id)->whereNull('deleted_at')->pluck('league_id');
        $asReferee = DB::table('league_referees')->where('user_id', $user->id)->where('status', 'active')
            ->whereNull('deleted_at')->pluck('league_id');
        $asAdmin = DB::table('leagues')->where('admin_user_id', $user->id)->pluck('id');

        $ids = self::ints($asPlayer->merge($asManager)->merge($asReferee)->merge($asAdmin)->all());

        return $ids === [] ? [] : self::ints(League::query()
            ->whereIn('id', $ids)
            ->where('status', LeagueStatus::ACTIVE)
            ->pluck('id')
            ->all());
    }

    public function activeLeagueIds(): array
    {
        return self::ints(League::query()->where('status', LeagueStatus::ACTIVE)->pluck('id')->all());
    }

    public function visibleTournaments(array $leagueIds, CarbonInterface $finishedSince): Collection
    {
        return Tournament::query()
            ->whereIn('league_id', $leagueIds)
            ->where(function (Builder $query) use ($finishedSince): void {
                $query->whereIn('status', [TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS])
                    ->orWhere(fn (Builder $finished) => $finished
                        ->where('status', TournamentStatus::FINISHED)
                        ->whereHas('matches', fn (Builder $match) => $match->where('match_datetime', '>=', $finishedSince)));
            })
            ->with('league')
            ->orderBy('league_id')
            ->orderBy('name')
            ->get();
    }

    public function myRegistrationIds(User $user, array $tournamentIds): array
    {
        if ($tournamentIds === []) {
            return [];
        }

        $asPlayer = DB::table('rosters')
            ->join('players', 'players.id', '=', 'rosters.player_id')
            ->where('players.user_id', $user->id)
            ->where('rosters.status', RosterStatus::ACTIVE->value)
            ->whereIn('rosters.tournament_id', $tournamentIds)
            ->pluck('rosters.registration_id');
        $asManager = Registration::query()
            ->whereIn('tournament_id', $tournamentIds)
            ->whereHas('team', fn (Builder $team) => $team->where('manager_user_id', $user->id))
            ->pluck('id');

        $ids = self::ints($asPlayer->merge($asManager)->all());
        sort($ids);

        return $ids;
    }

    public function matches(
        array $tournamentIds,
        ?array $registrationIds,
        ?CarbonInterface $from,
        ?CarbonInterface $to,
        array $statuses,
        bool $newestFirst,
        int $offset = 0,
        ?int $limit = null,
    ): Collection {
        $query = GameMatch::query()
            ->whereIn('tournament_id', $tournamentIds)
            ->whereNotNull('home_registration_id')
            ->whereNotNull('away_registration_id')
            ->whereNotNull('match_datetime')
            ->whereIn('status', $statuses)
            ->when($registrationIds !== null, fn (Builder $q) => $q->where(fn (Builder $side) => $side
                ->whereIn('home_registration_id', $registrationIds ?? [])
                ->orWhereIn('away_registration_id', $registrationIds ?? [])))
            ->when($from !== null, fn (Builder $q) => $q->where('match_datetime', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('match_datetime', '<=', $to))
            ->orderBy('match_datetime', $newestFirst ? 'desc' : 'asc')
            ->orderBy('id', $newestFirst ? 'desc' : 'asc')
            ->with(self::matchRelations());

        if ($offset > 0) {
            $query->skip($offset);
        }

        if ($limit !== null) {
            $query->take($limit);
        }

        return $query->get();
    }

    public function matchDates(array $tournamentIds, ?array $registrationIds, CarbonInterface $from, CarbonInterface $to): array
    {
        $dates = $this->baseQuery($tournamentIds, $registrationIds)
            ->whereBetween('match_datetime', [$from, $to])
            ->whereIn('status', [MatchStatus::SCHEDULED->value, MatchStatus::PLAYED->value])
            ->pluck('match_datetime')
            // match_datetime viene con cast a fecha; si llega como texto también se acepta.
            ->map(fn (mixed $value) => ($value instanceof CarbonInterface ? $value : Carbon::parse(self::string($value)))->toDateString())
            ->unique()
            ->sort()
            ->values()
            ->all();

        return array_values($dates);
    }

    public function nearestMatchDatetime(array $tournamentIds, ?array $registrationIds, CarbonInterface $before, CarbonInterface $after): ?CarbonInterface
    {
        $statuses = [MatchStatus::SCHEDULED->value, MatchStatus::PLAYED->value];
        $previous = $this->baseQuery($tournamentIds, $registrationIds)->whereIn('status', $statuses)
            ->where('match_datetime', '<', $before)->max('match_datetime');
        $next = $this->baseQuery($tournamentIds, $registrationIds)->whereIn('status', $statuses)
            ->where('match_datetime', '>', $after)->min('match_datetime');

        $previous = $previous === null ? null : Carbon::parse(self::string($previous));
        $next = $next === null ? null : Carbon::parse(self::string($next));

        if ($previous === null || $next === null) {
            return $previous ?? $next;
        }

        // La más cercana a la semana que se ve; si empatan, la que viene.
        return $before->diffInSeconds($previous, true) < $after->diffInSeconds($next, true) ? $previous : $next;
    }

    /**
     * Partidos con los dos equipos definidos y fecha, de estos torneos y (si se pide) de estas inscripciones.
     *
     * @param  list<int>  $tournamentIds
     * @param  list<int>|null  $registrationIds
     * @return Builder<GameMatch>
     */
    private function baseQuery(array $tournamentIds, ?array $registrationIds): Builder
    {
        return GameMatch::query()
            ->whereIn('tournament_id', $tournamentIds)
            ->whereNotNull('home_registration_id')
            ->whereNotNull('away_registration_id')
            ->whereNotNull('match_datetime')
            ->when($registrationIds !== null, fn (Builder $q) => $q->where(fn (Builder $side) => $side
                ->whereIn('home_registration_id', $registrationIds ?? [])
                ->orWhereIn('away_registration_id', $registrationIds ?? [])));
    }

    public function eventsOf(GameMatch $match): BaseCollection
    {
        return DB::table('match_events as e')
            ->where('e.match_id', $match->id)
            ->where('e.is_voided', false)
            ->leftJoin('players as p', 'p.id', '=', 'e.player_id')
            ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->leftJoin('players as rp', 'rp.id', '=', 'e.related_player_id')
            ->leftJoin('users as ru', 'ru.id', '=', 'rp.user_id')
            // El minuto vuelve a empezar en cada tiempo: primero se ordena por tiempo.
            ->orderByRaw("CASE e.period WHEN 'second_half' THEN 2 WHEN 'extra_first' THEN 3 WHEN 'extra_second' THEN 4 ELSE 1 END")
            ->orderByRaw('e.minute is null, e.minute')
            ->orderBy('e.id')
            ->get([
                'e.id', 'e.type', 'e.minute', 'e.period', 'e.registration_id', 'e.player_id', 'e.related_player_id',
                'u.first_name', 'u.last_name', 'ru.first_name as related_first_name', 'ru.last_name as related_last_name',
            ])
            ->map(function (stdClass $event) use ($match): array {
                $registrationId = self::int($event->registration_id);
                $playerId = self::nullableInt($event->player_id);
                $relatedId = self::nullableInt($event->related_player_id);

                return [
                    'id' => self::int($event->id),
                    'type' => self::string($event->type),
                    'minute' => self::nullableInt($event->minute),
                    'period' => $event->period === null ? null : self::string($event->period),
                    'registration_id' => $registrationId,
                    'player' => $playerId === null ? null : [
                        'player_id' => $playerId,
                        'name' => self::name($event->first_name, $event->last_name),
                        'jersey_number' => $this->jersey($registrationId, $playerId, $match->tournament_id),
                    ],
                    'related_player' => $relatedId === null ? null : [
                        'player_id' => $relatedId,
                        'name' => self::name($event->related_first_name, $event->related_last_name),
                        'jersey_number' => $this->jersey($registrationId, $relatedId, $match->tournament_id),
                    ],
                ];
            })
            ->values();
    }

    public function lineupsOf(GameMatch $match): BaseCollection
    {
        return DB::table('scans as s')
            ->where('s.match_id', $match->id)
            ->where('s.result', 'valid')
            ->whereNotNull('s.player_id')
            ->whereNotNull('s.registration_id')
            ->join('players as p', 'p.id', '=', 's.player_id')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->leftJoin('rosters as r', fn ($join) => $join
                ->on('r.player_id', '=', 's.player_id')
                ->on('r.registration_id', '=', 's.registration_id')
                ->whereIn('r.status', [RosterStatus::ACTIVE->value, RosterStatus::REMOVED->value]))
            ->groupBy('s.registration_id', 's.player_id', 'u.first_name', 'u.last_name')
            ->orderBy('s.registration_id')
            ->get([
                's.registration_id', 's.player_id', 'u.first_name', 'u.last_name',
                DB::raw('MAX(r.jersey_number) as jersey_number'),
            ])
            ->map(fn (stdClass $row): array => [
                'registration_id' => self::int($row->registration_id),
                'player_id' => self::int($row->player_id),
                'name' => self::name($row->first_name, $row->last_name),
                'jersey_number' => self::nullableInt($row->jersey_number),
            ])
            ->values();
    }

    public function playedRegularMatches(int $tournamentId): Collection
    {
        return GameMatch::query()
            ->where('tournament_id', $tournamentId)
            ->where('phase', MatchPhase::REGULAR_STAGE)
            ->where('status', MatchStatus::PLAYED)
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->orderBy('match_datetime')
            ->orderBy('id')
            ->get();
    }

    public function playerTotals(int $tournamentId): BaseCollection
    {
        return DB::table('match_events as e')
            ->join('matches as m', 'm.id', '=', 'e.match_id')
            ->join('players as p', 'p.id', '=', 'e.player_id')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->join('registrations as reg', 'reg.id', '=', 'e.registration_id')
            ->join('teams as t', 't.id', '=', 'reg.team_id')
            ->where('m.tournament_id', $tournamentId)
            ->where('m.status', MatchStatus::PLAYED->value)
            ->whereNull('m.deleted_at')
            ->where('e.is_voided', false)
            ->whereIn('e.type', ['goal', 'yellow_card', 'red_card'])
            ->groupBy('e.player_id', 'e.registration_id', 'u.first_name', 'u.last_name', 't.name')
            ->get([
                'e.player_id', 'e.registration_id', 'u.first_name', 'u.last_name', 't.name as team_name',
                DB::raw("SUM(CASE WHEN e.type = 'goal' THEN 1 ELSE 0 END) as goals"),
                DB::raw("SUM(CASE WHEN e.type = 'yellow_card' THEN 1 ELSE 0 END) as yellow_cards"),
                DB::raw("SUM(CASE WHEN e.type = 'red_card' THEN 1 ELSE 0 END) as red_cards"),
            ])
            ->map(fn (stdClass $row): array => [
                'player_id' => self::int($row->player_id),
                'name' => self::name($row->first_name, $row->last_name),
                'team_name' => self::string($row->team_name),
                'registration_id' => self::int($row->registration_id),
                'goals' => self::int($row->goals),
                'yellow_cards' => self::int($row->yellow_cards),
                'red_cards' => self::int($row->red_cards),
            ])
            ->values();
    }

    /** @var array<string, int|null> */
    private array $jerseys = [];

    private function jersey(int $registrationId, int $playerId, int $tournamentId): ?int
    {
        $key = $registrationId.'-'.$playerId;

        if (! array_key_exists($key, $this->jerseys)) {
            $jersey = DB::table('rosters')
                ->where('tournament_id', $tournamentId)
                ->where('registration_id', $registrationId)
                ->where('player_id', $playerId)
                ->whereIn('status', [RosterStatus::ACTIVE->value, RosterStatus::REMOVED->value])
                ->orderByDesc('id')
                ->value('jersey_number');
            $this->jerseys[$key] = self::nullableInt($jersey);
        }

        return $this->jerseys[$key];
    }

    /**
     * Ids sin repetir de una consulta (pluck devuelve mixed).
     *
     * @param  array<array-key, mixed>  $values
     * @return list<int>
     */
    private static function ints(array $values): array
    {
        return array_values(array_unique(array_map(self::int(...), array_values($values))));
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : self::int($value);
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function name(mixed $first, mixed $last): string
    {
        return trim(self::string($first).' '.self::string($last));
    }
}
