<?php

namespace Tests\Unit\Helpers;

use App\Helpers\LongDate;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class LongDateTest extends TestCase
{
    public function test_formats_the_day_with_the_full_month_in_spanish(): void
    {
        $this->assertSame('1 de enero', LongDate::format(CarbonImmutable::parse('2027-01-01')));
        $this->assertSame('7 de noviembre', LongDate::format(CarbonImmutable::parse('2026-11-07 20:00:00')));
        $this->assertSame('31 de diciembre', LongDate::format(CarbonImmutable::parse('2026-12-31')));
    }
}
