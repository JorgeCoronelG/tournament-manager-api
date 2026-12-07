<?php

namespace App\Data\Billing;

use App\Core\Enum\PaymentStatus;
use App\Models\BillingPeriod;
use Carbon\CarbonImmutable;

/**
 * Un mes de facturación informativa de un torneo.
 */
final readonly class PeriodData
{
    public const STARTED = 'started';

    public const UPCOMING = 'upcoming';

    /**
     * @param  array{name: string|null, percentage: float}|null  $discount
     * @param  array<string, mixed>|null  $adjustment  Solo en periodos guardados que tienen un ajuste manual.
     */
    public function __construct(
        public int $number,
        public CarbonImmutable $startsOn,
        public CarbonImmutable $endsOn,
        public float $listPrice,
        public ?array $discount,
        public float $discountAmount,
        public float $amount,
        public string $status,
        // null en el periodo por iniciar, que no se guarda.
        public ?PaymentStatus $paymentStatus = null,
        // null en el periodo por iniciar, que no se guarda.
        public ?int $id = null,
        public ?array $adjustment = null,
    ) {}

    public static function fromModel(BillingPeriod $period): self
    {
        return new self(
            number: $period->number,
            startsOn: $period->starts_on,
            endsOn: $period->ends_on,
            listPrice: $period->list_price,
            discount: $period->discount_percentage === null ? null : ['name' => $period->discount_name, 'percentage' => $period->discount_percentage],
            discountAmount: $period->discount_amount,
            amount: $period->amount,
            status: self::STARTED,
            paymentStatus: $period->payment_status,
            id: $period->id,
            adjustment: self::adjustmentOf($period),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function adjustmentOf(BillingPeriod $period): ?array
    {
        if ($period->adjusted_at === null) {
            return null;
        }

        $adjuster = $period->adjuster;

        return [
            'reason' => $period->adjustment_reason,
            'adjusted_by' => $adjuster === null ? null : ['id' => $adjuster->id, 'name' => trim($adjuster->first_name.' '.$adjuster->last_name)],
            'adjusted_at' => $period->adjusted_at,
            'original' => [
                'discount_name' => $period->original_discount_name,
                'discount_percentage' => $period->original_discount_percentage,
                'discount_amount' => $period->original_discount_amount,
                'amount' => $period->original_amount,
            ],
        ];
    }
}
