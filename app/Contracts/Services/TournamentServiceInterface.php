<?php

namespace App\Contracts\Services;

use App\Core\Classes\ListQuery;
use App\Core\Contracts\BaseServiceInterface;
use App\Core\Enum\TournamentGender;
use App\Core\Enum\TournamentStatus;
use App\Data\Tournaments\TournamentData;
use App\Models\League;
use App\Models\Tournament;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseServiceInterface<Tournament>
 */
interface TournamentServiceInterface extends BaseServiceInterface
{
    /**
     * @return LengthAwarePaginator<int, Tournament>
     */
    /**
     * Torneos de la liga; `$statuses` deja solo esos estados y `$excludeStatuses` quita esos (se aplican ambos); vacíos no filtran.
     *
     * @param  list<TournamentStatus>  $statuses
     * @param  list<TournamentStatus>  $excludeStatuses
     * @return LengthAwarePaginator<int, Tournament>
     */
    public function paginateByLeague(
        League $league,
        ListQuery $query,
        ?string $search,
        ?TournamentGender $gender,
        array $statuses = [],
        array $excludeStatuses = []
    ): LengthAwarePaginator;

    /**
     * Historial: torneos finalizados de la liga (más reciente primero) con `teams_count`, `playoffs_count` y `end_date`.
     *
     * @return LengthAwarePaginator<int, Tournament>
     */
    public function paginateHistory(League $league, ?string $search, ?int $year, int $perPage): LengthAwarePaginator;

    /**
     * @return list<int> años con al menos un torneo finalizado, de mayor a menor
     */
    public function historyYears(League $league): array;

    public function createInLeague(League $league, TournamentData $data): Tournament;

    /**
     * Planeación: todos los campos. En curso: solo el nombre. Finalizado: 422.
     */
    public function updateTournament(Tournament $tournament, TournamentData $data): Tournament;

    /**
     * Solo avanza un paso: planeación → en curso → finalizado; cualquier otra transición: 422.
     */
    public function changeStatus(Tournament $tournament, TournamentStatus $status, ?int $leaguePlanId = null, bool $ignoreBilling = false): Tournament;

    /**
     * Baja lógica, solo en planeación (422 en otro estado).
     */
    public function deleteTournament(Tournament $tournament): void;
}
