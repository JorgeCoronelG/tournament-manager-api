<?php

namespace Tests\Feature\Plans;

use App\Models\Plan;

class PlanInUse extends Plan
{
    protected $table = 'plans';

    public function isInUse(): bool
    {
        return true;
    }
}
