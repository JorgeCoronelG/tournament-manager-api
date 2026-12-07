<?php

namespace App\Helpers;

use App\Core\Enum\DiscountDuration;
use App\Core\Enum\TournamentStatus;
use App\Data\Billing\PeriodData;
use App\Models\Tournament;
use Carbon\CarbonImmutable;

/**
 * Periodos mensuales de un torneo. Solo informa: nada se cobra ni se guarda.
 */
class BillingPeriodCalculator
{
    /**
     * Periodos iniciados a la fecha de corte (`finished_at` o, sin finalizar, hoy) y, sin finalizar, el próximo.
     *
     * @return list<PeriodData>
     */
    public static function calculate(
        CarbonImmutable $startDate,
        float $monthlyPrice,
        ?string $discountName,
        ?float $discountPercentage,
        ?DiscountDuration $discountDurationType,
        ?int $discountDurationMonths,
        ?CarbonImmutable $finishedAt,
        CarbonImmutable $today,
    ): array {
        $start = $startDate->startOfDay();
        $cutoff = ($finishedAt ?? $today)->toDateString();
        $periods = [];

        for ($number = 1; ; $number++) {
            // Siempre desde la fecha original: encadenar arrastraría el recorte de un mes corto (31 ene, 28 feb, 28 mar).
            $startsOn = $start->addMonthsNoOverflow($number - 1);
            $started = $startsOn->toDateString() <= $cutoff;

            if (! $started && $finishedAt !== null) {
                return $periods;
            }

            $discounted = $discountPercentage !== null && (
                $discountDurationType === DiscountDuration::WHOLE_TOURNAMENT
                || ($discountDurationType === DiscountDuration::MONTHS && $number <= (int) $discountDurationMonths)
            );
            $amounts = self::amounts($monthlyPrice, $discounted ? $discountPercentage : null);

            $periods[] = new PeriodData(
                number: $number,
                startsOn: $startsOn,
                endsOn: $start->addMonthsNoOverflow($number)->subDay(),
                listPrice: round($monthlyPrice, 2),
                discount: $discounted ? ['name' => $discountName, 'percentage' => $discountPercentage] : null,
                discountAmount: $amounts['discount_amount'],
                amount: $amounts['amount'],
                status: $started ? PeriodData::STARTED : PeriodData::UPCOMING,
            );

            if (! $started) {
                return $periods;
            }
        }
    }

    /**
     * Importe y descuento de un mes con ese porcentaje (null o 0: precio de lista). Una sola fórmula para el cálculo
     * de los periodos y para el ajuste manual.
     *
     * @return array{amount: float, discount_amount: float}
     */
    public static function amounts(float $listPrice, ?float $percentage): array
    {
        $amount = round($percentage === null ? $listPrice : $listPrice * (1 - $percentage / 100), 2);

        return ['amount' => $amount, 'discount_amount' => round($listPrice - $amount, 2)];
    }

    /**
     * Los periodos de un torneo facturable, con hoy como referencia.
     *
     * @return list<PeriodData>
     */
    public static function forTournament(Tournament $tournament): array
    {
        return self::calculate(
            $tournament->start_date->toImmutable(),
            (float) $tournament->monthly_price,
            $tournament->discount_name,
            $tournament->discount_percentage,
            $tournament->discount_duration_type,
            $tournament->discount_duration_months,
            $tournament->status === TournamentStatus::FINISHED ? $tournament->finished_at?->toImmutable() : null,
            CarbonImmutable::today(),
        );
    }
}
