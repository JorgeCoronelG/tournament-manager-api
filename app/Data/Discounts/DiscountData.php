<?php

namespace App\Data\Discounts;

use App\Core\Enum\DiscountDuration;
use Spatie\LaravelData\Data;

class DiscountData extends Data
{
    public function __construct(
        public string $name,
        public ?float $percentage = null,
        public ?DiscountDuration $duration_type = null,
        public ?int $duration_months = null,
    ) {}
}
