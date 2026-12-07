<?php

namespace App\Services;

use App\Contracts\Repositories\BillingPeriodRepositoryInterface;
use App\Contracts\Services\BillingAdjustmentServiceInterface;
use App\Core\Enum\Message;
use App\Core\Enum\PaymentStatus;
use App\Exceptions\CustomErrorException;
use App\Helpers\BillingPeriodCalculator;
use App\Models\BillingPeriod;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class BillingAdjustmentService implements BillingAdjustmentServiceInterface
{
    public const ADJUSTMENT_NAME = 'Ajuste manual';

    public function __construct(protected BillingPeriodRepositoryInterface $billingPeriodRepository) {}

    public function adjust(BillingPeriod $period, float $percentage, string $reason, User $actor): BillingPeriod
    {
        return DB::transaction(function () use ($period, $percentage, $reason, $actor): BillingPeriod {
            // El pago se revisa con la fila bloqueada: nadie lo marca entre la lectura y el guardado.
            $locked = $this->lockUnpaid($period);
            $amounts = BillingPeriodCalculator::amounts($locked->list_price, $percentage);
            $values = [
                'discount_name' => self::ADJUSTMENT_NAME,
                'discount_percentage' => $percentage,
                'discount_amount' => $amounts['discount_amount'],
                'amount' => $amounts['amount'],
                'payment_status' => $this->statusFor($amounts['amount']),
                'adjusted_at' => now(),
                'adjusted_by' => $actor->id,
                'adjustment_reason' => $reason,
            ];

            // El original se guarda solo la primera vez: un segundo ajuste parte del ajustado, no del plan.
            if ($locked->adjusted_at === null) {
                $values += [
                    'original_discount_name' => $locked->discount_name,
                    'original_discount_percentage' => $locked->discount_percentage,
                    'original_discount_amount' => $locked->discount_amount,
                    'original_amount' => $locked->amount,
                ];
            }

            return $this->billingPeriodRepository->updateAdjustment($locked, $values)->load('adjuster');
        });
    }

    public function removeAdjustment(BillingPeriod $period): BillingPeriod
    {
        return DB::transaction(function () use ($period): BillingPeriod {
            $locked = $this->lockUnpaid($period);

            if ($locked->adjusted_at === null) {
                throw new CustomErrorException(Message::BILLING_PERIOD_NOT_ADJUSTED, Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return $this->billingPeriodRepository->updateAdjustment($locked, [
                'discount_name' => $locked->original_discount_name,
                'discount_percentage' => $locked->original_discount_percentage,
                'discount_amount' => $locked->original_discount_amount ?? 0,
                'amount' => $locked->original_amount ?? $locked->list_price,
                'payment_status' => $this->statusFor($locked->original_amount ?? $locked->list_price),
                'adjusted_at' => null,
                'adjusted_by' => null,
                'adjustment_reason' => null,
                'original_discount_name' => null,
                'original_discount_percentage' => null,
                'original_discount_amount' => null,
                'original_amount' => null,
            ])->load('adjuster');
        });
    }

    /**
     * @throws CustomErrorException
     */
    private function lockUnpaid(BillingPeriod $period): BillingPeriod
    {
        $locked = $this->billingPeriodRepository->lockById($period->id);

        if ($locked->payment_status === PaymentStatus::PAID) {
            throw new CustomErrorException(Message::BILLING_PERIOD_PAID_NOT_ADJUSTABLE, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $locked;
    }

    private function statusFor(float $amount): PaymentStatus
    {
        return $amount > 0 ? PaymentStatus::PENDING : PaymentStatus::NO_CHARGE;
    }
}
