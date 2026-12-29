<?php

namespace App\Contracts\Repositories;

use App\Core\Contracts\BaseRepositoryInterface;
use App\Core\Enum\BillingSort;
use App\Core\Enum\PaymentStatus;
use App\Models\BillingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseRepositoryInterface<BillingPeriod>
 */
interface BillingPeriodRepositoryInterface extends BaseRepositoryInterface
{
    /**
     * Inserta las filas que no existan por (torneo, número), sin tocar las demás. Devuelve cuántas creó.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function insertMissing(array $rows): int;

    /**
     * Periodos que inician en el rango, ordenados por `$sort` y después por liga, torneo, inicio e id;
     * con torneo y liga aunque estén eliminados.
     *
     * @param  'asc'|'desc'  $direction  Solo aplica a `$sort`; los desempates son siempre ascendentes.
     * @return LengthAwarePaginator<int, BillingPeriod>
     */
    public function paginateStartingBetween(CarbonImmutable $from, CarbonImmutable $to, ?int $leagueId, ?int $tournamentId, ?PaymentStatus $status, int $perPage, ?BillingSort $sort = null, string $direction = 'asc', ?CarbonImmutable $startedUntil = null): LengthAwarePaginator;

    /**
     * Sumas de todo el conjunto filtrado, en una consulta.
     *
     * @return array{total_amount: float, total_list_price: float, total_discount: float, count: int}
     */
    public function totalsStartingBetween(CarbonImmutable $from, CarbonImmutable $to, ?int $leagueId, ?int $tournamentId, ?PaymentStatus $status, ?CarbonImmutable $startedUntil = null): array;

    /**
     * Inicio del periodo pendiente más antiguo de cada torneo; los que no deben nada no aparecen.
     *
     * @param  list<int>  $tournamentIds
     * @return array<int, CarbonImmutable>
     */
    public function oldestPendingStartByTournament(array $tournamentIds): array;

    /**
     * Torneos de la liga con algún periodo pendiente, del que debe desde antes al último.
     *
     * @return list<array{id: int, name: string, starts_on: CarbonImmutable}>
     */
    public function oldestPendingByLeague(int $leagueId): array;

    /**
     * Periodos pendientes que inician ese día, de torneos no eliminados, con su torneo, liga y administrador.
     *
     * @return Collection<int, BillingPeriod>
     */
    public function findPendingStartingOn(CarbonImmutable $date): Collection;

    /**
     * El periodo con la fila bloqueada; solo dentro de una transacción.
     */
    public function lockById(int $id): BillingPeriod;

    /**
     * Los periodos que existan de esos ids, bloqueados en orden de id; solo dentro de una transacción.
     *
     * @param  list<int>  $ids
     * @return Collection<int, BillingPeriod>
     */
    public function lockByIds(array $ids): Collection;

    /**
     * Guarda un ajuste o un pago (o su retiro) con los valores dados.
     *
     * @param  array<string, mixed>  $values
     */
    public function updatePeriod(BillingPeriod $period, array $values): BillingPeriod;

    /**
     * @return Collection<int, BillingPeriod>
     */
    public function findByTournament(int $tournamentId): Collection;
}
