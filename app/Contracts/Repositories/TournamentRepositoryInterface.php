<?php

namespace App\Contracts\Repositories;

use App\Core\Classes\ListQuery;
use App\Core\Contracts\BaseRepositoryInterface;
use App\Core\Enum\TournamentGender;
use App\Core\Enum\TournamentStatus;
use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\Tournament;
use App\Models\TournamentGroup;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseRepositoryInterface<Tournament>
 */
interface TournamentRepositoryInterface extends BaseRepositoryInterface
{
    /**
     * Torneos no eliminados de una liga. `search` filtra por nombre; `$statuses` y `$excludeStatuses` por estado.
     *
     * @param  list<TournamentStatus>  $statuses
     * @param  list<TournamentStatus>  $excludeStatuses
     * @return LengthAwarePaginator<int, Tournament>
     */
    public function paginateByLeague(
        int $leagueId,
        ListQuery $query,
        ?string $search,
        ?TournamentGender $gender,
        array $statuses = [],
        array $excludeStatuses = []
    ): LengthAwarePaginator;

    /**
     * Torneos no eliminados de la liga cuyo estado es distinto del indicado.
     */
    /**
     * Torneos finalizados de la liga, del más reciente al más antiguo, con `teams_count` (inscripciones activas),
     * `playoffs_count` (grupos de liguilla) y `end_date` (fecha del último partido no cancelado; null si no hay).
     *
     * @return LengthAwarePaginator<int, Tournament>
     */
    public function paginateHistory(int $leagueId, ?string $search, ?int $year, int $perPage): LengthAwarePaginator;

    /**
     * Años distintos (de la fecha de inicio) de los torneos finalizados de la liga, de mayor a menor.
     *
     * @return list<int>
     */
    public function historyYears(int $leagueId): array;

    public function countByLeagueExceptStatus(int $leagueId, TournamentStatus $status): int;

    /**
     * Bloquea la fila de la liga hasta terminar la transacción: serializa quienes comprueban sus límites.
     */
    public function lockLeague(int $leagueId): League;

    /**
     * Torneos en planeación, en curso y en liguilla de la liga (más antiguo primero) con `active_registrations`:
     * inscripciones activas que cuentan, sin las de equipos vetados.
     *
     * @return Collection<int, Tournament>
     */
    public function usageByLeague(int $leagueId): Collection;

    /**
     * @param  list<TournamentStatus>  $statuses
     */
    public function countByLeagueAndStatuses(int $leagueId, array $statuses): int;

    /**
     * Crea el torneo en la liga indicada, siempre en planeación.
     *
     * @param  array<string, mixed>  $data
     */
    public function createInLeague(int $leagueId, array $data): Tournament;

    /**
     * Crea el grupo único de fase regular ("Fase regular") con el que nace todo torneo.
     */
    public function createRegularStageGroup(Tournament $tournament): TournamentGroup;

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateModel(Tournament $tournament, array $data): Tournament;

    public function updateStatus(Tournament $tournament, TournamentStatus $status): Tournament;

    /**
     * Cambia a en curso guardando el plan de la liga y la copia de su nombre, tope y precio.
     * Con `$withDiscount` copia también el descuento del plan al torneo.
     */
    public function activateWithPlan(Tournament $tournament, LeaguePlan $leaguePlan, bool $withDiscount = false): Tournament;

    /**
     * Torneos con plan guardado que pueden tener un periodo en el rango: iniciados a más tardar en `$to` y, sin
     * finalizar o finalizados desde `$from`. Cargan su liga, aunque esté eliminada.
     *
     * @return Collection<int, Tournament>
     */
    public function findBillingCandidates(CarbonImmutable $from, CarbonImmutable $to, ?int $leagueId, ?int $tournamentId = null): Collection;

    /**
     * Torneos en curso o en liguilla con plan guardado, con su liga aunque esté eliminada.
     *
     * @return Collection<int, Tournament>
     */
    public function findActiveBillable(?int $leagueId, ?int $tournamentId): Collection;

    /**
     * Torneos facturables de la liga, por nombre.
     *
     * @return Collection<int, Tournament>
     */
    public function findBillableByLeague(int $leagueId): Collection;

    /**
     * Todos los torneos facturables, con sus periodos guardados.
     *
     * @return Collection<int, Tournament>
     */
    public function findBillable(): Collection;
}
