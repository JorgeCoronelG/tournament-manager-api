<?php

namespace App\Services;

use App\Contracts\Repositories\BillingPeriodRepositoryInterface;
use App\Contracts\Repositories\TournamentRepositoryInterface;
use App\Contracts\Services\BillingPeriodSyncServiceInterface;
use App\Core\Enum\PaymentStatus;
use App\Data\Billing\PeriodData;
use App\Helpers\BillingPeriodCalculator;
use App\Models\Tournament;
use Throwable;

class BillingPeriodSyncService implements BillingPeriodSyncServiceInterface
{
    public function __construct(
        protected BillingPeriodRepositoryInterface $billingPeriodRepository,
        protected TournamentRepositoryInterface $tournamentRepository
    ) {}

    public function syncTournament(Tournament $tournament): int
    {
        if (! $tournament->isBillable()) {
            return 0;
        }

        // Los listados precargan la relación: sin periodos nuevos no se consulta ni se escribe.
        $existing = $tournament->loadMissing('billingPeriods')->billingPeriods->pluck('number')->flip();
        $now = now();
        $rows = [];

        foreach (BillingPeriodCalculator::forTournament($tournament) as $period) {
            if ($period->status !== PeriodData::STARTED || $existing->has($period->number)) {
                continue;
            }

            $rows[] = [
                'tournament_id' => $tournament->id,
                'league_id' => $tournament->league_id,
                'number' => $period->number,
                'starts_on' => $period->startsOn->toDateString(),
                'ends_on' => $period->endsOn->toDateString(),
                'list_price' => $period->listPrice,
                'discount_name' => $period->discount['name'] ?? null,
                'discount_percentage' => $period->discount['percentage'] ?? null,
                'discount_amount' => $period->discountAmount,
                'amount' => $period->amount,
                'payment_status' => ($period->amount === 0.0 ? PaymentStatus::NO_CHARGE : PaymentStatus::PENDING)->value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $created = $this->billingPeriodRepository->insertMissing($rows);

        if ($rows !== []) {
            $tournament->unsetRelation('billingPeriods');
        }

        return $created;
    }

    public function syncAll(): array
    {
        $created = 0;
        $failed = 0;

        foreach ($this->tournamentRepository->findBillable() as $tournament) {
            try {
                $created += $this->syncTournament($tournament);
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        return ['created' => $created, 'failed' => $failed];
    }
}
