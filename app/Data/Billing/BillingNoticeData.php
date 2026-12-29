<?php

namespace App\Data\Billing;

use App\Helpers\LongDate;
use App\Models\Tournament;
use Carbon\CarbonImmutable;

/**
 * Un torneo dentro de un aviso de cobro. Solo lleva lo que puede ver el administrador de liga.
 */
final readonly class BillingNoticeData
{
    public function __construct(
        public Tournament $tournament,
        public PeriodData $period,
        // Primer día bloqueado del torneo, según su pendiente más antiguo. null en el aviso previo.
        public ?CarbonImmutable $blockedFrom = null,
        public bool $suspended = false,
    ) {}

    public function dates(): string
    {
        return 'del '.LongDate::format($this->period->startsOn).' al '.LongDate::format($this->period->endsOn);
    }

    public function amount(): string
    {
        return self::money($this->period->amount);
    }

    public function listPrice(): string
    {
        return self::money($this->period->listPrice);
    }

    /**
     * Descuento aplicado, p. ej. «Lanzamiento, -$99.75»; null sin descuento.
     */
    public function discount(): ?string
    {
        if ($this->period->discountAmount <= 0) {
            return null;
        }

        return implode(', ', array_filter([$this->period->discount['name'] ?? null, '-'.self::money($this->period->discountAmount)]));
    }

    private static function money(float $value): string
    {
        return '$'.number_format($value, 2);
    }
}
