<?php

namespace Tests\Unit\Helpers;

use App\Helpers\ShortDate;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class ShortDateTest extends TestCase
{
    public function test_writes_the_day_without_zero_and_the_short_month(): void
    {
        $this->assertSame('7 nov', ShortDate::format(CarbonImmutable::parse('2026-11-07')));
        $this->assertSame('3 ene', ShortDate::format(CarbonImmutable::parse('2027-01-03 20:00:00')));
        $this->assertSame('19 dic', ShortDate::format(CarbonImmutable::parse('2026-12-19')));
    }
}
