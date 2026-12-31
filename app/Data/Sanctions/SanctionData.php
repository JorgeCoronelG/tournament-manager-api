<?php

namespace App\Data\Sanctions;

use App\Core\Enum\SanctionDuration;
use Spatie\LaravelData\Data;

class SanctionData extends Data
{
    public function __construct(
        public SanctionDuration $duration_type,
        public string $reason,
        public ?int $matches = null,
        public ?int $months = null,
    ) {}
}
