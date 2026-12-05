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
            $amount = round($discounted ? $monthlyPrice * (1 - $discountPercentage / 100) : $monthlyPrice, 2);

            $periods[] = new PeriodData(
                number: $number,
                startsOn: $startsOn,
                endsOn: $start->addMonthsNoOverflow($number)->subDay(),
                listPrice: round($monthlyPrice, 2),
                discount: $discounted ? ['name' => $discountName, 'percentage' => $discountPercentage] : null,
                discountAmount: round($monthlyPrice - $amount, 2),
                amount: $amount,
                status: $started ? PeriodData::STARTED : PeriodData::UPCOMING,
            );

            if (! $started) {
                return $periods;
            }
        }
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
