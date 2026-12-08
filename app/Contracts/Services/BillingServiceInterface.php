<?php

namespace App\Contracts\Services;

use App\Core\Enum\BillingSort;
use App\Core\Enum\PaymentStatus;
use App\Data\Billing\BillingAccessData;
use App\Data\Billing\PeriodData;
use App\Exceptions\CustomErrorException;
use App\Models\League;
use App\Models\Tournament;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface BillingServiceInterface
{
    /**
     * Periodos guardados que inician en el mes, paginados, con los totales de todo el conjunto filtrado.
     *
     * @param  'asc'|'desc'  $direction  Solo aplica a `$sort`; los desempates son siempre ascendentes.
     * @return array{rows: LengthAwarePaginator<int, array{tournament: Tournament, period: PeriodData, overdue: bool, blocked_from: string|null}>, totals: array{total_amount: float, total_list_price: float, total_discount: float, count: int}}
     */
    public function month(CarbonImmutable $month, ?int $leagueId, ?int $tournamentId, ?PaymentStatus $status, int $perPage, ?BillingSort $sort = null, string $direction = 'asc', bool $overdueOnly = false): array;

    /**
     * El siguiente periodo por cobrar de cada torneo en curso o en liguilla. Se calcula y no se guarda.
     *
     * @return array{rows: list<array{tournament: Tournament, period: PeriodData}>, totals: array{total_amount: float, count: int}}
     */
    public function upcomingCharges(?int $leagueId, ?int $tournamentId): array;

    /**
     * Los próximos cobros de una liga, por inicio del periodo y nombre del torneo.
     *
     * @return array{rows: list<array{tournament: Tournament, period: PeriodData}>, totals: array{total_amount: float, count: int}}
     */
    public function leagueUpcomingCharges(int $leagueId): array;

    /**
     * Opciones del filtro de liga: solo las que tienen algo facturable.
     *
     * @return Collection<int, League>
     */
    public function leagueOptions(): Collection;

    /**
     * @return Collection<int, Tournament>
     */
    public function tournamentOptions(int $leagueId): Collection;

    /**
     * @return array{tournament: Tournament, periods: list<PeriodData>, standings: array<int, array{overdue: bool, blocked_from: string|null}>, billing_access: BillingAccessData}
     *
     * @throws CustomErrorException Si el torneo no es facturable.
     */
    public function tournament(Tournament $tournament): array;
}
