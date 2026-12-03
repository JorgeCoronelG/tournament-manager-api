<?php

namespace App\Data\Plans;

use Spatie\LaravelData\Data;

class PlanData extends Data
{
    public function __construct(
        public string $name,
        public ?int $max_teams = null,
        public ?float $monthly_price = null,
    ) {}
}
