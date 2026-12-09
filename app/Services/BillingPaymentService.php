<?php

namespace App\Services;

use App\Contracts\Repositories\BillingPeriodRepositoryInterface;
use App\Contracts\Services\BillingPaymentServiceInterface;
use App\Core\Enum\Message;
use App\Core\Enum\PaymentMethod;
use App\Core\Enum\PaymentStatus;
use App\Exceptions\CustomErrorException;
use App\Models\BillingPeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class BillingPaymentService implements BillingPaymentServiceInterface
{
    public function __construct(protected BillingPeriodRepositoryInterface $billingPeriodRepository) {}

    public function markAsPaid(array $periodIds, CarbonImmutable $paidOn, PaymentMethod $method, ?string $note, User $actor): Collection
    {
        return DB::transaction(function () use ($periodIds, $paidOn, $method, $note, $actor): Collection {
            $periods = $this->billingPeriodRepository->lockByIds($periodIds);
            $payable = $periods->where('payment_status', PaymentStatus::PENDING)->modelKeys();
            $invalid = array_values(array_diff($periodIds, $payable));

            if ($invalid !== []) {
                throw new CustomErrorException(Message::BILLING_PAYMENT_PERIODS_NOT_PENDING, Response::HTTP_UNPROCESSABLE_ENTITY, [
                    'message' => Message::BILLING_PAYMENT_PERIODS_NOT_PENDING,
                    'invalid_period_ids' => $invalid,
                ]);
            }

            $now = now();

            foreach ($periods as $period) {
                $this->billingPeriodRepository->updatePeriod($period, [
                    'payment_status' => PaymentStatus::PAID,
                    'paid_on' => $paidOn->toDateString(),
                    'payment_method' => $method,
                    'payment_note' => $note,
                    'paid_at' => $now,
                    'paid_by' => $actor->id,
                ]);
            }

            return $periods->load(['adjuster', 'payer']);
        });
    }

    public function undo(BillingPeriod $period): BillingPeriod
    {
        return DB::transaction(function () use ($period): BillingPeriod {
            $locked = $this->billingPeriodRepository->lockById($period->id);

            if ($locked->payment_status !== PaymentStatus::PAID) {
                throw new CustomErrorException(Message::BILLING_PERIOD_NOT_PAID, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return $this->billingPeriodRepository->updatePeriod($locked, [
                'payment_status' => PaymentStatus::PENDING,
                'paid_on' => null,
                'payment_method' => null,
                'payment_note' => null,
                'paid_at' => null,
                'paid_by' => null,
            ])->load(['adjuster', 'payer']);
        });
    }
}
