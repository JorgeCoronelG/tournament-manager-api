<?php

namespace App\Services;

use App\Contracts\Repositories\FeedRepositoryInterface;
use App\Contracts\Services\FeedServiceInterface;
use App\Contracts\Services\PlayoffServiceInterface;
use App\Contracts\Services\StandingServiceInterface;
use App\Core\Enum\MatchStatus;
use App\Core\Enum\Message;
use App\Exceptions\CustomErrorException;
use App\Models\GameMatch;
use App\Models\Tournament;
use App\Models\User;
use App\Repositories\FeedRepository;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpFoundation\Response;

class FeedService implements FeedServiceInterface
{
    /** Un torneo terminado sigue en Inicio y Tabla mientras haya tenido partidos en estos días. */
    private const FINISHED_VISIBLE_DAYS = 30;

    private const FORM_LENGTH = 5;

    private const TOP_SCORERS = 7;

    private const TOP_CARDS = 5;

    /** Recordatorio del próximo partido en Inicio: de hoy a 5 días. */
    private const REMINDER_DAYS = 5;

    /** Un partido de hoy sigue en el recordatorio hasta 2 horas después de su hora de inicio. */
    private const REMINDER_GRACE_HOURS = 2;

    /** @var array<int, Collection<int, Tournament>> */
    private array $visible = [];

    public function __construct(
        protected FeedRepositoryInterface $feedRepository,
        protected StandingServiceInterface $standingService,
        protected PlayoffServiceInterface $playoffService,
    ) {}

    public function home(User $user, ?int $tournamentId, bool $mine): array
    {
        $tournaments = $this->tournaments($user);
        $myRegistrations = $this->feedRepository->myRegistrationIds($user, $this->ids($tournaments));
        [$tournamentIds, $registrationIds] = $this->filter($tournaments, $myRegistrations, $tournamentId, $mine);

        $today = now()->startOfDay();
        $all = array_map(fn (MatchStatus $status) => $status->value, MatchStatus::cases());

        return [
            'today' => $this->feedRepository->matches($tournamentIds, $registrationIds, $today, $today->copy()->endOfDay(), $all, false),
            'upcoming' => $this->feedRepository->matches(
                $tournamentIds,
                $registrationIds,
                $today->copy()->addDay(),
                $today->copy()->addDays(self::UPCOMING_DAYS)->endOfDay(),
                [MatchStatus::SCHEDULED->value],
                false
            ),
            'results' => $this->page($tournamentIds, $registrationIds, 0),
            'tournaments' => $tournaments,
            'my_registration_ids' => $myRegistrations,
        ];
    }

    public function results(User $user, ?int $tournamentId, bool $mine, int $cursor): array
    {
        $tournaments = $this->tournaments($user);
        $myRegistrations = $this->feedRepository->myRegistrationIds($user, $this->ids($tournaments));
        [$tournamentIds, $registrationIds] = $this->filter($tournaments, $myRegistrations, $tournamentId, $mine);

        return $this->page($tournamentIds, $registrationIds, $cursor);
    }

    public function week(User $user, CarbonInterface $start, ?int $tournamentId, bool $mine): array
    {
        $tournaments = $this->tournaments($user);
        $allIds = $this->ids($tournaments);
        $myRegistrations = $this->feedRepository->myRegistrationIds($user, $allIds);
        [$tournamentIds, $registrationIds] = $this->filter($tournaments, $myRegistrations, $tournamentId, $mine);

        $from = CarbonImmutable::parse($start->toDateString())->startOfDay();
        $to = $from->addDays(6)->endOfDay();
        $all = array_map(fn (MatchStatus $status) => $status->value, MatchStatus::cases());

        $matches = $this->feedRepository->matches($tournamentIds, $registrationIds, $from, $to, $all, false);

        // Semana vacía: si es por el filtro "Mi equipo", avisar que hay de otros equipos; y la semana más cercana con
        // partidos para el botón "Ir a la semana del...".
        $othersThisWeek = false;
        $nearest = null;

        if ($matches->isEmpty()) {
            if ($registrationIds !== null) {
                $othersThisWeek = $this->feedRepository->matches($tournamentIds, null, $from, $to, $all, false, 0, 1)->isNotEmpty();
            }

            $nearest = $this->feedRepository->nearestMatchDatetime($tournamentIds, $registrationIds, $from, $to)?->toDateString();
        }

        // Recordatorio: los partidos de los equipos del usuario de hoy a 5 días, sin importar la semana ni el torneo.
        $today = now()->startOfDay();
        $reminders = $myRegistrations === [] ? new Collection : $this->feedRepository->matches(
            $allIds,
            $myRegistrations,
            now()->subHours(self::REMINDER_GRACE_HOURS),
            $today->copy()->addDays(self::REMINDER_DAYS)->endOfDay(),
            [MatchStatus::SCHEDULED->value],
            false
        );

        return [
            'start' => $from->toDateString(),
            'matches' => $matches,
            'reminders' => $reminders,
            'tournaments' => $tournaments,
            'my_registration_ids' => $myRegistrations,
            'other_teams_play' => $othersThisWeek,
            'nearest_date' => $nearest,
        ];
    }

    public function calendar(User $user, CarbonInterface $from, CarbonInterface $to, ?int $tournamentId, bool $mine): array
    {
        $tournaments = $this->tournaments($user);
        $myRegistrations = $this->feedRepository->myRegistrationIds($user, $this->ids($tournaments));
        [$tournamentIds, $registrationIds] = $this->filter($tournaments, $myRegistrations, $tournamentId, $mine);

        return $this->feedRepository->matchDates($tournamentIds, $registrationIds, $from->copy()->startOfDay(), $to->copy()->endOfDay());
    }

    public function match(User $user, GameMatch $match): array
    {
        $this->assertVisible($user, $match->tournament_id);

        $match->load(FeedRepository::matchRelations());

        $events = array_values($this->feedRepository->eventsOf($match)
            ->map(fn (array $event) => ['id' => (string) $event['id']] + $event)
            ->all());

        $registered = $this->feedRepository->lineupsOf($match);
        $lineups = [];

        foreach ([$match->home, $match->away] as $side) {
            if ($side === null) {
                continue;
            }

            $players = $registered->where('registration_id', $side->id);

            if ($players->isEmpty()) {
                continue;
            }

            $lineups[] = [
                'registration_id' => $side->id,
                'team_name' => $side->team->name ?? '',
                'players' => array_values($players
                    ->map(fn (array $row) => [
                        'player_id' => $row['player_id'],
                        'name' => $row['name'],
                        'jersey_number' => $row['jersey_number'],
                    ])
                    ->sortBy('jersey_number')
                    ->all()),
            ];
        }

        return [
            'match' => $match,
            'events' => $events,
            'lineups' => $lineups,
            'my_registration_ids' => $this->feedRepository->myRegistrationIds($user, [$match->tournament_id]),
        ];
    }

    public function stats(User $user, Tournament $tournament): array
    {
        $this->assertVisible($user, $tournament->id);

        $results = $this->resultsByRegistration($tournament->id);
        // Misma clasificación a liguilla que la tabla del panel web.
        $qualified = $this->playoffService->withQualification($tournament, $this->standingService->standings($tournament, null));

        /** @var list<array{group_id: int|null, group_name: string|null, rows: list<array<string, mixed>>}> $qualifiedGroups */
        $qualifiedGroups = $qualified['groups'];

        $groups = array_map(fn (array $group) => [
            'group_id' => $group['group_id'],
            'group_name' => $group['group_name'],
            'rows' => array_map(fn (array $row) => [
                'position' => $row['position'],
                'registration_id' => $row['registration_id'],
                'team' => ['id' => $row['team_id'], 'name' => $row['team_name'], 'logo_url' => $row['logo_url']],
                'withdrawn' => $row['withdrawn'],
                'played' => $row['played'],
                'won' => $row['won'],
                'drawn' => $row['drawn'],
                'lost' => $row['lost'],
                'goals_for' => $row['goals_for'],
                'goals_against' => $row['goals_against'],
                'goal_difference' => $row['goal_difference'],
                'points' => $row['points'],
                'form' => array_slice($this->resultsOf($results, $row['registration_id']), -self::FORM_LENGTH),
                'win_streak' => $this->winStreak($this->resultsOf($results, $row['registration_id'])),
                'playoff' => $row['playoff'],
                'playoff_pending' => $row['playoff_pending'],
            ], $group['rows']),
        ], $qualifiedGroups);

        $totals = $this->feedRepository->playerTotals($tournament->id);

        $scorers = $totals->filter(fn (array $row) => $row['goals'] > 0)
            ->sort(fn (array $a, array $b) => [$b['goals'], $a['name']] <=> [$a['goals'], $b['name']])
            ->take(self::TOP_SCORERS)
            ->map(fn (array $row) => array_diff_key($row, ['yellow_cards' => 1, 'red_cards' => 1]))
            ->values()->all();

        $cards = $totals->filter(fn (array $row) => $row['yellow_cards'] + $row['red_cards'] > 0)
            // Total de tarjetas, luego rojas, luego nombre.
            ->sort(fn (array $a, array $b) => [$b['yellow_cards'] + $b['red_cards'], $b['red_cards'], $a['name']]
                <=> [$a['yellow_cards'] + $a['red_cards'], $a['red_cards'], $b['name']])
            ->take(self::TOP_CARDS)
            ->map(fn (array $row) => array_diff_key($row, ['goals' => 1]))
            ->values()->all();

        return [
            'tournament' => ['id' => $tournament->id, 'name' => $tournament->name, 'status' => $tournament->status->value],
            'my_registration_ids' => $this->feedRepository->myRegistrationIds($user, [$tournament->id]),
            'groups' => $groups,
            'playoffs' => $qualified['playoffs'],
            'scorers' => $scorers,
            'cards' => $cards,
        ];
    }

    /**
     * Todos los resultados (G, E, P) de cada inscripción en la fase regular, del más viejo al más reciente.
     *
     * @return array<int, list<string>>
     */
    private function resultsByRegistration(int $tournamentId): array
    {
        $results = [];

        foreach ($this->feedRepository->playedRegularMatches($tournamentId) as $match) {
            $home = (int) $match->home_score;
            $away = (int) $match->away_score;

            foreach ([[$match->home_registration_id, $home, $away], [$match->away_registration_id, $away, $home]] as [$id, $for, $against]) {
                if ($id === null) {
                    continue;
                }

                $results[$id][] = $for > $against ? 'G' : ($for < $against ? 'P' : 'E');
            }
        }

        return $results;
    }

    /**
     * @param  array<int, list<string>>  $results
     * @return list<string>
     */
    private function resultsOf(array $results, mixed $registrationId): array
    {
        return is_int($registrationId) ? ($results[$registrationId] ?? []) : [];
    }

    /**
     * Victorias seguidas hasta el último partido jugado; un empate o una derrota la regresan a cero.
     *
     * @param  list<string>  $results
     */
    private function winStreak(array $results): int
    {
        $streak = 0;

        foreach (array_reverse($results) as $result) {
            if ($result !== 'G') {
                break;
            }

            $streak++;
        }

        return $streak;
    }

    /**
     * @param  list<int>  $tournamentIds
     * @param  list<int>|null  $registrationIds
     * @return array{data: Collection<int, GameMatch>, next_cursor: string|null}
     */
    private function page(array $tournamentIds, ?array $registrationIds, int $offset): array
    {
        // Uno de más para saber si hay otra página.
        $rows = $this->feedRepository->matches(
            $tournamentIds,
            $registrationIds,
            null,
            now()->startOfDay()->subSecond(),
            [MatchStatus::PLAYED->value, MatchStatus::CANCELLED->value],
            true,
            $offset,
            self::RESULTS_PAGE_SIZE + 1
        );

        $more = $rows->count() > self::RESULTS_PAGE_SIZE;

        return [
            'data' => $rows->take(self::RESULTS_PAGE_SIZE)->values(),
            'next_cursor' => $more ? (string) ($offset + self::RESULTS_PAGE_SIZE) : null,
        ];
    }

    /**
     * Torneos e inscripciones a consultar según el filtro. Un torneo que no es visible deja la lista vacía.
     *
     * @param  Collection<int, Tournament>  $tournaments
     * @param  list<int>  $myRegistrations
     * @return array{0: list<int>, 1: list<int>|null}
     */
    private function filter(Collection $tournaments, array $myRegistrations, ?int $tournamentId, bool $mine): array
    {
        $ids = $this->ids($tournaments);

        if ($tournamentId !== null) {
            $ids = in_array($tournamentId, $ids, true) ? [$tournamentId] : [];
        }

        return [$ids, $mine ? $myRegistrations : null];
    }

    /**
     * @return Collection<int, Tournament>
     */
    private function tournaments(User $user): Collection
    {
        if (! isset($this->visible[$user->id])) {
            $leagues = $this->feedRepository->relatedLeagueIds($user);
            $since = now()->subDays(self::FINISHED_VISIBLE_DAYS);
            // Sin liga propia (un jugador o delegado que aún no tiene equipo) no ve torneos ajenos: la app muestra su
            // estado vacío (mejoras de Jorge, 15 dic 2026, punto 1).
            $this->visible[$user->id] = $leagues === [] ? new Collection : $this->feedRepository->visibleTournaments($leagues, $since);
        }

        return $this->visible[$user->id];
    }

    /**
     * @param  Collection<int, Tournament>  $tournaments
     * @return list<int>
     */
    private function ids(Collection $tournaments): array
    {
        return array_values($tournaments->map(fn (Tournament $tournament) => $tournament->id)->all());
    }

    /**
     * @throws CustomErrorException
     */
    private function assertVisible(User $user, int $tournamentId): void
    {
        if (! in_array($tournamentId, $this->ids($this->tournaments($user)), true)) {
            throw new CustomErrorException(Message::MODEL_NOT_FOUND_EXCEPTION, Response::HTTP_NOT_FOUND);
        }
    }
}
