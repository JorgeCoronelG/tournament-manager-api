<?php

namespace App\Services;

use App\Contracts\Repositories\LeaguePlanRepositoryInterface;
use App\Contracts\Repositories\PlayoffRepositoryInterface;
use App\Contracts\Repositories\RegistrationRepositoryInterface;
use App\Contracts\Repositories\RosterRepositoryInterface;
use App\Contracts\Repositories\TournamentRepositoryInterface;
use App\Contracts\Services\BillingPeriodSyncServiceInterface;
use App\Contracts\Services\GroupServiceInterface;
use App\Contracts\Services\SanctionProgressServiceInterface;
use App\Contracts\Services\TournamentBillingAccessServiceInterface;
use App\Contracts\Services\TournamentServiceInterface;
use App\Core\BaseService;
use App\Core\Classes\ListQuery;
use App\Core\Enum\Message;
use App\Core\Enum\Sport;
use App\Core\Enum\Tiebreaker;
use App\Core\Enum\TournamentGender;
use App\Core\Enum\TournamentGroupType;
use App\Core\Enum\TournamentStatus;
use App\Data\Tournaments\TournamentData;
use App\Exceptions\CustomErrorException;
use App\Models\League;
use App\Models\Tournament;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelData\Optional;
use Symfony\Component\HttpFoundation\Response;

/**
 * @extends BaseService<Tournament>
 */
class TournamentService extends BaseService implements TournamentServiceInterface
{
    private const MIN_TEAMS_TO_START = 2;

    public function __construct(
        protected TournamentRepositoryInterface $tournamentRepository,
        protected RegistrationRepositoryInterface $registrationRepository,
        protected RosterRepositoryInterface $rosterRepository,
        protected GroupServiceInterface $groupService,
        protected PlayoffRepositoryInterface $playoffRepository,
        protected LeaguePlanRepositoryInterface $leaguePlanRepository,
        protected BillingPeriodSyncServiceInterface $billingPeriodSync,
        protected TournamentBillingAccessServiceInterface $billingAccess,
        protected SanctionProgressServiceInterface $sanctions,
    ) {
        parent::__construct($tournamentRepository);
    }

    public function paginateByLeague(
        League $league,
        ListQuery $query,
        ?string $search,
        ?TournamentGender $gender,
        array $statuses = [],
        array $excludeStatuses = []
    ): LengthAwarePaginator {
        return $this->tournamentRepository->paginateByLeague($league->id, $query, $search, $gender, $statuses, $excludeStatuses);
    }

    public function paginateHistory(League $league, ?string $search, ?int $year, int $perPage): LengthAwarePaginator
    {
        return $this->tournamentRepository->paginateHistory($league->id, $search, $year, $perPage);
    }

    public function historyYears(League $league): array
    {
        return $this->tournamentRepository->historyYears($league->id);
    }

    public function createInLeague(League $league, TournamentData $data): Tournament
    {
        return DB::transaction(function () use ($league, $data) {
            $tournament = $this->tournamentRepository->createInLeague($league->id, array_merge(
                $this->baseAttributes($data),
                [
                    'sport' => ($data->sport ?? Sport::default())->value,
                    'rounds' => Tournament::DEFAULT_ROUNDS,
                    'match_duration_minutes' => Tournament::DEFAULT_MATCH_DURATION_MINUTES,
                    'walkover_goals' => Tournament::DEFAULT_WALKOVER_GOALS,
                    'tiebreakers' => Tiebreaker::defaults(),
                ],
                $this->configAttributes($data)
            ));

            // Todo torneo tiene siempre al menos un grupo de fase regular.
            $this->tournamentRepository->createRegularStageGroup($tournament);

            return $tournament;
        });
    }

    public function updateTournament(Tournament $tournament, TournamentData $data): Tournament
    {
        $this->assertSportUnchangedWithRegistrations($tournament, $data);

        switch ($tournament->status) {
            case TournamentStatus::FINISHED:
                throw new CustomErrorException(Message::TOURNAMENT_FINISHED_NOT_EDITABLE, Response::HTTP_UNPROCESSABLE_ENTITY);
            case TournamentStatus::IN_PROGRESS:
            case TournamentStatus::PLAYOFFS:
                // Género y edades ya afectan a los rosters: el resto de campos debe llegar sin cambios.
                if ($this->changesLockedFields($tournament, $data)) {
                    throw new CustomErrorException(Message::TOURNAMENT_IN_PROGRESS_ONLY_NAME, Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                // Los campos de plantilla se editan mientras la liguilla no haya iniciado.
                if ($this->changesRosterFields($tournament, $data) && $tournament->playoffsStarted()) {
                    throw new CustomErrorException(Message::TOURNAMENT_PLAYOFFS_STARTED_LOCKED, Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                $this->assertConfigUnchanged($tournament, $data);
                $this->assertRosterSizeFits($tournament, $data);

                // Los goles del por default se editan en curso, no en liguilla; cambiarlos no toca los ya registrados.
                if ($tournament->status === TournamentStatus::PLAYOFFS && $data->walkover_goals !== null && $data->walkover_goals !== $tournament->walkover_goals) {
                    throw new CustomErrorException(Message::TOURNAMENT_WALKOVER_GOALS_LOCKED, Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                return $this->tournamentRepository->updateModel($tournament, [
                    'name' => $data->name,
                    'max_roster_size' => $data->max_roster_size,
                    'min_matches_for_playoffs' => $data->min_matches_for_playoffs,
                ] + ($data->walkover_goals !== null ? ['walkover_goals' => $data->walkover_goals] : []));
            default:
                $this->assertRosterSizeFits($tournament, $data);

                return $this->tournamentRepository->updateModel(
                    $tournament,
                    array_merge(
                        $this->baseAttributes($data),
                        ['sport' => ($data->sport ?? $tournament->sport)->value],
                        $this->configAttributes($data)
                    )
                );
        }
    }

    public function changeStatus(Tournament $tournament, TournamentStatus $status, ?int $leaguePlanId = null, bool $ignoreBilling = false): Tournament
    {
        $this->assertTransitionAllowed($tournament, $status);

        // La deuda vencida de cualquier torneo de la liga impide activar (salvo al superadministrador).
        if ($status === TournamentStatus::IN_PROGRESS && ! $ignoreBilling) {
            $this->billingAccess->assertLeagueCanActivate($tournament->league_id);
        }

        // La fecha de inicio es la referencia de facturación y elegibilidad: aplica a cualquier rol.
        if ($status === TournamentStatus::IN_PROGRESS
            && $tournament->start_date->format('Y-m-d') < today()->toDateString()) {
            throw new CustomErrorException(Message::TOURNAMENT_START_DATE_PASSED, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($status === TournamentStatus::IN_PROGRESS
            && $this->participatingTeams($tournament) < self::MIN_TEAMS_TO_START) {
            throw new CustomErrorException(Message::TOURNAMENT_START_NEEDS_TEAMS, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($status === TournamentStatus::IN_PROGRESS
            && $this->registrationRepository->countActiveWithoutGroup($tournament->id) > 0) {
            throw new CustomErrorException(Message::TOURNAMENT_START_NEEDS_GROUPS, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($status === TournamentStatus::IN_PROGRESS) {
            $this->groupService->assertReadyToStart($tournament);
        }

        if ($status !== TournamentStatus::IN_PROGRESS) {
            return DB::transaction(function () use ($tournament, $status): Tournament {
                $tournament = $this->tournamentRepository->updateStatus($tournament, $status);

                if ($status === TournamentStatus::FINISHED) {
                    $this->billingPeriodSync->syncTournament($tournament);
                    $this->sanctions->closeTournament($tournament);
                }

                return $tournament;
            });
        }

        return $this->activate($tournament, $leaguePlanId);
    }

    /**
     * Activa con un plan de la liga. Con la liga bloqueada, dos peticiones simultáneas no pueden ocupar el mismo
     * último lugar; con el torneo bloqueado, no entran inscripciones entre el conteo de equipos y el guardado.
     * Aplica a cualquier usuario.
     *
     * @throws CustomErrorException
     */
    private function activate(Tournament $tournament, ?int $leaguePlanId): Tournament
    {
        return DB::transaction(function () use ($tournament, $leaguePlanId): Tournament {
            $league = $this->tournamentRepository->lockLeague($tournament->league_id);
            $this->assertTransitionAllowed($this->registrationRepository->lockTournament($tournament->id), TournamentStatus::IN_PROGRESS);

            $leaguePlans = $this->leaguePlanRepository->findByLeague($league);
            $unprocessable = Response::HTTP_UNPROCESSABLE_ENTITY;

            if ($leaguePlans->isEmpty()) {
                throw new CustomErrorException(Message::TOURNAMENT_LEAGUE_WITHOUT_PLANS, $unprocessable);
            }

            if ($leaguePlanId === null) {
                throw new CustomErrorException(Message::TOURNAMENT_PLAN_REQUIRED, $unprocessable);
            }

            $leaguePlan = $leaguePlans->firstWhere('id', $leaguePlanId)
                ?? throw new CustomErrorException(Message::TOURNAMENT_PLAN_NOT_IN_LEAGUE, $unprocessable);

            if ($leaguePlan->occupied() >= $leaguePlan->quantity) {
                throw new CustomErrorException(Message::TOURNAMENT_PLAN_FULL, $unprocessable);
            }

            $teams = $this->participatingTeams($tournament);

            if ($teams > $leaguePlan->max_teams) {
                throw new CustomErrorException(Message::getMessagePlanTeamsExceeded($teams, $leaguePlan->max_teams), $unprocessable);
            }

            // El uso se toma en la misma transacción: si la activación falla, no se consume.
            $withDiscount = $this->leaguePlanRepository->consumeDiscount($leaguePlan);

            $tournament = $this->tournamentRepository->activateWithPlan($tournament, $leaguePlan, $withDiscount);
            // Con inicio hoy, el periodo 1 existe desde la activación.
            $this->billingPeriodSync->syncTournament($tournament);

            return $tournament;
        });
    }

    /**
     * Planeación -> en curso; en curso -> finalizado solo sin liguillas (a liguilla se pasa cerrando la fase regular);
     * liguilla -> finalizado. Cualquier otro salto o regreso se rechaza.
     */
    private function assertTransitionAllowed(Tournament $tournament, TournamentStatus $status): void
    {
        $unprocessable = Response::HTTP_UNPROCESSABLE_ENTITY;
        $from = $tournament->status;

        if ($from === TournamentStatus::IN_PROGRESS && $status === TournamentStatus::PLAYOFFS) {
            throw new CustomErrorException(Message::TOURNAMENT_TO_PLAYOFFS_USE_CLOSE, $unprocessable);
        }

        $allowed = match ($from) {
            TournamentStatus::PLANNING => $status === TournamentStatus::IN_PROGRESS,
            TournamentStatus::IN_PROGRESS, TournamentStatus::PLAYOFFS => $status === TournamentStatus::FINISHED,
            TournamentStatus::FINISHED => false,
        };

        if (! $allowed) {
            throw new CustomErrorException(Message::getMessageInvalidTournamentTransition($from->label(), $status->label()), $unprocessable);
        }

        if ($from === TournamentStatus::PLAYOFFS && $this->hasUndecidedPlayoffTies($tournament)) {
            throw new CustomErrorException(Message::PLAYOFFS_PENDING_MATCHES, $unprocessable);
        }

        if ($from === TournamentStatus::IN_PROGRESS
            && $tournament->groups()->where('type', TournamentGroupType::PLAYOFF)->exists()) {
            throw new CustomErrorException(Message::TOURNAMENT_FINISH_HAS_PLAYOFFS, $unprocessable);
        }
    }

    private function hasUndecidedPlayoffTies(Tournament $tournament): bool
    {
        $groupIds = $tournament->groups()->where('type', TournamentGroupType::PLAYOFF)->pluck('id')->map(fn (mixed $id) => is_numeric($id) ? (int) $id : 0)->values()->all();

        return $groupIds !== [] && $this->playoffRepository->hasUndecidedTies(array_values($groupIds));
    }

    public function deleteTournament(Tournament $tournament): void
    {
        if ($tournament->status !== TournamentStatus::PLANNING) {
            throw new CustomErrorException(Message::TOURNAMENT_DELETE_ONLY_PLANNING, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        DB::transaction(function () use ($tournament) {
            $this->registrationRepository->deleteByTournament($tournament->id);
            $this->delete($tournament->id);
        });
    }

    /**
     * Equipos inscritos que juegan: los vetados conservan su inscripción pero no cuentan.
     */
    private function participatingTeams(Tournament $tournament): int
    {
        return $this->registrationRepository->countActiveByTournament($tournament->id)
            - $this->registrationRepository->countBannedTeamsByTournament($tournament->id);
    }

    /**
     * Sin `sport` en el body se conserva el actual. Con equipos inscritos (activos o vetados) no cambia.
     */
    private function assertSportUnchangedWithRegistrations(Tournament $tournament, TournamentData $data): void
    {
        if ($data->sport !== null
            && $data->sport !== $tournament->sport
            && $this->registrationRepository->countActiveByTournament($tournament->id) > 0) {
            throw new CustomErrorException(Message::TOURNAMENT_SPORT_LOCKED, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Atributos del body sin los de configuración, que solo se envían si vienen en la petición. El límite de amarillas
     * va aquí: toArray() lo omite si no vino, y null es un valor válido («sin límite»).
     *
     * @return array<string, mixed>
     */
    private function baseAttributes(TournamentData $data): array
    {
        return Arr::except($data->toArray(), ['rounds', 'match_duration_minutes', 'tiebreakers', 'walkover_goals']);
    }

    /**
     * Vueltas, duración, desempates y goles del por default que llegaron en la petición; los omitidos conservan su valor (o el default al crear).
     *
     * @return array<string, mixed>
     */
    private function configAttributes(TournamentData $data): array
    {
        return array_filter([
            'rounds' => $data->rounds,
            'match_duration_minutes' => $data->match_duration_minutes,
            'tiebreakers' => $data->tiebreakers,
            'walkover_goals' => $data->walkover_goals,
        ], fn (mixed $value) => $value !== null);
    }

    /**
     * Vueltas, duración, desempates y límite de amarillas solo se editan en planeación; en curso un valor distinto al guardado se rechaza
     * y uno igual se ignora.
     */
    private function assertConfigUnchanged(Tournament $tournament, TournamentData $data): void
    {
        if (($data->rounds !== null && $data->rounds !== $tournament->rounds)
            || ($data->match_duration_minutes !== null && $data->match_duration_minutes !== $tournament->match_duration_minutes)
            || ($data->tiebreakers !== null && $data->tiebreakers !== $tournament->tiebreakers)
            || (! $data->yellow_card_limit instanceof Optional && $data->yellow_card_limit !== $tournament->yellow_card_limit)) {
            throw new CustomErrorException(Message::TOURNAMENT_CONFIG_PLANNING_ONLY, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    private function changesRosterFields(Tournament $tournament, TournamentData $data): bool
    {
        return $tournament->max_roster_size !== $data->max_roster_size
            || $tournament->min_matches_for_playoffs !== $data->min_matches_for_playoffs;
    }

    /**
     * El máximo no puede quedar por debajo de los jugadores (activos y pendientes) que ya tiene algún equipo.
     */
    private function assertRosterSizeFits(Tournament $tournament, TournamentData $data): void
    {
        if ($data->max_roster_size === null) {
            return;
        }

        $largest = $this->rosterRepository->largestOpenRoster($tournament->id);

        if ($largest !== null && $largest['players'] > $data->max_roster_size) {
            throw new CustomErrorException(
                Message::getMessageMaxRosterBelowCurrent($data->max_roster_size, $largest['team'], $largest['players']),
                Response::HTTP_UNPROCESSABLE_ENTITY
            );
        }
    }

    private function changesLockedFields(Tournament $tournament, TournamentData $data): bool
    {
        return $tournament->gender !== $data->gender
            || $tournament->min_age !== $data->min_age
            || $tournament->max_age !== $data->max_age
            || $tournament->start_date->format('Y-m-d') !== $data->start_date;
    }
}
