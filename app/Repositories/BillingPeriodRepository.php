<?php

namespace App\Repositories;

use App\Contracts\Repositories\BillingPeriodRepositoryInterface;
use App\Core\BaseRepository;
use App\Core\Classes\ListQuery;
use App\Core\Enum\BillingSort;
use App\Core\Enum\PaymentStatus;
use App\Models\BillingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * @extends BaseRepository<BillingPeriod>
 */
class BillingPeriodRepository extends BaseRepository implements BillingPeriodRepositoryInterface
{
    public function __construct(BillingPeriod $entity)
    {
        parent::__construct($entity);
    }

    public function insertMissing(array $rows): int
    {
        // El índice único decide: si otra ejecución ya la creó, la fila se omite sin error.
        return $rows === [] ? 0 : $this->entity->newQuery()->insertOrIgnore($rows);
    }

    /**
     * @param  'asc'|'desc'  $direction
     */
    public function paginateStartingBetween(CarbonImmutable $from, CarbonImmutable $to, ?int $leagueId, ?int $tournamentId, ?PaymentStatus $status, int $perPage, ?BillingSort $sort = null, string $direction = 'asc', ?CarbonImmutable $startedUntil = null): LengthAwarePaginator
    {
        $withDeleted = fn (Relation $relation) => $relation->withoutGlobalScope(SoftDeletingScope::class);

        $query = $this->startingBetween($from, $to, $leagueId, $tournamentId, $status, $startedUntil)
            ->select('billing_periods.*')
            // Solo para ordenar; incluyen las ligas y los torneos eliminados.
            ->join('leagues', 'leagues.id', '=', 'billing_periods.league_id')
            ->join('tournaments', 'tournaments.id', '=', 'billing_periods.tournament_id')
            ->with(['adjuster', 'payer', 'tournament' => $withDeleted, 'tournament.league' => $withDeleted]);

        if ($sort !== null) {
            $this->orderByColumn($query, $sort, $direction);
        }

        return (new ListQuery(perPage: $perPage))->paginate(
            // Desempate y orden por defecto; el id deja la paginación estable.
            $query->orderBy('leagues.name')
                ->orderBy('tournaments.name')
                ->orderBy('billing_periods.starts_on')
                ->orderBy('billing_periods.id')
        );
    }

    /**
     * @param  Builder<BillingPeriod>  $query
     * @param  'asc'|'desc'  $direction
     */
    private function orderByColumn(Builder $query, BillingSort $sort, string $direction): void
    {
        if ($sort === BillingSort::STATUS) {
            // Orden propio, no alfabético: pendiente, pagado, sin cobro.
            $query->orderByRaw(
                'CASE billing_periods.payment_status WHEN ? THEN 1 WHEN ? THEN 2 ELSE 3 END '.($direction === 'desc' ? 'desc' : 'asc'),
                [PaymentStatus::PENDING->value, PaymentStatus::PAID->value]
            );

            return;
        }

        $query->orderBy(match ($sort) {
            BillingSort::LEAGUE => 'leagues.name',
            BillingSort::TOURNAMENT => 'tournaments.name',
            BillingSort::PERIOD => 'billing_periods.starts_on',
            BillingSort::AMOUNT => 'billing_periods.amount',
        }, $direction);
    }

    public function totalsStartingBetween(CarbonImmutable $from, CarbonImmutable $to, ?int $leagueId, ?int $tournamentId, ?PaymentStatus $status, ?CarbonImmutable $startedUntil = null): array
    {
        $totals = (array) $this->startingBetween($from, $to, $leagueId, $tournamentId, $status, $startedUntil)
            ->toBase()
            ->selectRaw('count(*) as total_count, sum(amount) as amount, sum(list_price) as list_price, sum(discount_amount) as discount')
            ->first();

        return [
            'total_amount' => round((float) $totals['amount'], 2),
            'total_list_price' => round((float) $totals['list_price'], 2),
            'total_discount' => round((float) $totals['discount'], 2),
            'count' => (int) $totals['total_count'],
        ];
    }

    /**
     * @return Builder<BillingPeriod>
     */
    private function startingBetween(CarbonImmutable $from, CarbonImmutable $to, ?int $leagueId, ?int $tournamentId, ?PaymentStatus $status, ?CarbonImmutable $startedUntil): Builder
    {
        return $this->entity->newQuery()
            ->whereBetween('billing_periods.starts_on', [$from->toDateString(), $to->toDateString()])
            ->when($leagueId !== null, fn (Builder $query) => $query->where('billing_periods.league_id', $leagueId))
            ->when($tournamentId !== null, fn (Builder $query) => $query->where('billing_periods.tournament_id', $tournamentId))
            ->when($status !== null, fn (Builder $query) => $query->where('billing_periods.payment_status', $status))
            ->when($startedUntil !== null, fn (Builder $query) => $query->where('billing_periods.starts_on', '<=', $startedUntil?->toDateString()));
    }

    public function oldestPendingStartByTournament(array $tournamentIds): array
    {
        if ($tournamentIds === []) {
            return [];
        }

        $rows = $this->entity->newQuery()
            ->toBase()
            ->where('payment_status', PaymentStatus::PENDING->value)
            ->whereIn('tournament_id', $tournamentIds)
            ->groupBy('tournament_id')
            ->selectRaw('tournament_id, min(starts_on) as oldest')
            ->get();
        $oldest = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $oldest[(int) $row['tournament_id']] = CarbonImmutable::parse((string) $row['oldest'])->startOfDay();
        }

        return $oldest;
    }

    public function oldestPendingByLeague(int $leagueId): array
    {
        $rows = $this->entity->newQuery()
            ->toBase()
            ->join('tournaments', 'tournaments.id', '=', 'billing_periods.tournament_id')
            ->whereNull('tournaments.deleted_at')
            ->where('billing_periods.league_id', $leagueId)
            ->where('billing_periods.payment_status', PaymentStatus::PENDING->value)
            ->groupBy('tournaments.id', 'tournaments.name')
            ->selectRaw('tournaments.id, tournaments.name, min(billing_periods.starts_on) as oldest')
            ->orderBy('oldest')
            ->orderBy('tournaments.name')
            ->orderBy('tournaments.id')
            ->get();
        $tournaments = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $tournaments[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'starts_on' => CarbonImmutable::parse((string) $row['oldest'])->startOfDay(),
            ];
        }

        return $tournaments;
    }

    public function findPendingStartingOn(CarbonImmutable $date): Collection
    {
        return $this->entity->newQuery()
            ->where('payment_status', PaymentStatus::PENDING)
            ->where('starts_on', $date->toDateString())
            ->whereHas('tournament')
            ->with(['adjuster', 'payer', 'tournament.league.admin'])
            ->orderBy('league_id')
            ->orderBy('tournament_id')
            ->get();
    }

    public function findByTournament(int $tournamentId): Collection
    {
        return $this->entity->newQuery()->with(['adjuster', 'payer'])->where('tournament_id', $tournamentId)->orderBy('number')->get();
    }

    public function lockById(int $id): BillingPeriod
    {
        return $this->entity->newQuery()->lockForUpdate()->findOrFail($id);
    }

    public function lockByIds(array $ids): Collection
    {
        return $this->entity->newQuery()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
    }

    public function updatePeriod(BillingPeriod $period, array $values): BillingPeriod
    {
        $period->forceFill($values);
        $period->saveOrFail();

        return $period;
    }
}
