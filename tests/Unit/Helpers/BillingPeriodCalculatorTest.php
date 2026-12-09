<?php

namespace Tests\Unit\Helpers;

use App\Core\Enum\DiscountDuration;
use App\Data\Billing\PeriodData;
use App\Helpers\BillingPeriodCalculator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class BillingPeriodCalculatorTest extends TestCase
{
    /**
     * @return list<PeriodData>
     */
    private function periods(
        string $start,
        string $today,
        ?string $finishedAt = null,
        float $price = 399,
        ?float $percentage = null,
        ?DiscountDuration $type = null,
        ?int $months = null,
    ): array {
        return BillingPeriodCalculator::calculate(
            CarbonImmutable::parse($start),
            $price,
            $percentage === null ? null : 'Promo',
            $percentage,
            $type,
            $months,
            $finishedAt === null ? null : CarbonImmutable::parse($finishedAt),
            CarbonImmutable::parse($today),
        );
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function startDates(): array
    {
        return [
            'día 15' => ['2026-01-15', ['2026-01-15', '2026-02-15', '2026-03-15', '2026-04-15']],
            '31 de enero' => ['2026-01-31', ['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30']],
            '31 de enero bisiesto' => ['2028-01-31', ['2028-01-31', '2028-02-29', '2028-03-31', '2028-04-30']],
            'cruza de año' => ['2026-11-30', ['2026-11-30', '2026-12-30', '2027-01-30', '2027-02-28']],
            '29 de febrero' => ['2028-02-29', ['2028-02-29', '2028-03-29', '2028-04-29', '2028-05-29']],
        ];
    }

    /**
     * @dataProvider startDates
     *
     * @param  list<string>  $expected
     */
    public function test_periods_are_counted_from_the_original_date(string $start, array $expected): void
    {
        $periods = $this->periods($start, $expected[2]);

        $this->assertSame($expected, array_map(fn (PeriodData $period) => $period->startsOn->toDateString(), $periods));
        $this->assertSame(['started', 'started', 'started', 'upcoming'], array_column($periods, 'status'));

        foreach (array_slice($periods, 0, 3) as $index => $period) {
            $this->assertSame($periods[$index + 1]->startsOn->subDay()->toDateString(), $period->endsOn->toDateString());
        }
    }

    public function test_a_future_start_has_only_the_upcoming_period(): void
    {
        $periods = $this->periods('2026-12-01', '2026-10-26');

        $this->assertCount(1, $periods);
        $this->assertSame(['upcoming', '2026-12-01'], [$periods[0]->status, $periods[0]->startsOn->toDateString()]);
    }

    public function test_a_finished_tournament_stops_at_its_finish_date(): void
    {
        // El mismo día en que empieza un periodo, ese periodo cuenta; la hora no importa.
        $periods = $this->periods('2026-01-15', '2026-10-26', '2026-03-15 00:00:00');
        $this->assertSame(['started', 'started', 'started'], array_column($periods, 'status'));

        $this->assertCount(2, $this->periods('2026-01-15', '2026-10-26', '2026-03-14 23:59:59'));
        $this->assertSame([], $this->periods('2026-01-15', '2026-10-26', '2026-01-14'));
    }

    public function test_discounts_apply_to_their_periods(): void
    {
        $amounts = fn (?DiscountDuration $type, ?int $months, float $percentage = 50) => array_column(
            $this->periods('2026-01-01', '2026-02-01', percentage: $percentage, type: $type, months: $months),
            'amount'
        );

        $this->assertSame([199.5, 399.0, 399.0], $amounts(DiscountDuration::MONTHS, 1));
        $this->assertSame([199.5, 199.5, 399.0], $amounts(DiscountDuration::MONTHS, 2));
        $this->assertSame([199.5, 199.5, 199.5], $amounts(DiscountDuration::WHOLE_TOURNAMENT, null));
        $this->assertSame([0.0, 0.0, 0.0], $amounts(DiscountDuration::WHOLE_TOURNAMENT, null, 100));
    }

    public function test_rounds_to_cents_and_describes_the_discount(): void
    {
        [$period] = $this->periods('2026-12-01', '2026-10-26', percentage: 33.33, type: DiscountDuration::WHOLE_TOURNAMENT);

        $this->assertSame([399.0, 266.01, 132.99], [$period->listPrice, $period->amount, $period->discountAmount]);
        $this->assertSame(['name' => 'Promo', 'percentage' => 33.33], $period->discount);

        [$plain] = $this->periods('2026-12-01', '2026-10-26');
        $this->assertSame([399.0, 0.0, null], [$plain->amount, $plain->discountAmount, $plain->discount]);
    }
}
