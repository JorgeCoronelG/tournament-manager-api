<?php

namespace App\Contracts\Services;

use App\Core\Classes\ListQuery;
use App\Core\Contracts\BaseServiceInterface;
use App\Core\Enum\LeagueStatus;
use App\Models\League;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseServiceInterface<League>
 */
interface LeagueServiceInterface extends BaseServiceInterface
{
    /**
     * @return LengthAwarePaginator<int, League>
     */
    public function paginateAccessible(ListQuery $query, User $user, ?string $search): LengthAwarePaginator;

    /**
     * @return LengthAwarePaginator<int, League>
     */
    public function paginate(ListQuery $query, ?int $adminUserId, ?string $search, ?LeagueStatus $status = null): LengthAwarePaginator;

    /**
     * Resumen de los planes de la liga y su uso actual: cada plan con sus lugares ocupados y disponibles, los totales,
     * los torneos activos (con o sin plan) y, de cada torneo en planeación, en curso o en liguilla, sus inscripciones
     * activas. Cambio de forma: `plans` y `totals` reemplazan a `max_active_tournaments` y `max_teams_per_tournament`.
     * Los torneos activos sin plan cuentan en `usage.active_tournaments` pero no en `totals.occupied_total`.
     *
     * @return array{plans: list<array{id: int, plan_name: string, max_teams: int, monthly_price: float, quantity: int, occupied: int, available: int}>, totals: array{quantity_total: int, occupied_total: int, available_total: int}, usage: array{active_tournaments: int, tournaments: list<array{id: int, name: string, status: string, active_registrations: int}>}}
     */
    public function limits(League $league): array;

    /**
     * Activa o desactiva la liga sin tocar sus datos. Desactivar exige que no tenga torneos en curso ni en liguilla.
     */
    public function updateStatus(int $id, bool $isActive): League;
}
