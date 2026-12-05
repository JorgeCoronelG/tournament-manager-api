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
        );
    }
}
