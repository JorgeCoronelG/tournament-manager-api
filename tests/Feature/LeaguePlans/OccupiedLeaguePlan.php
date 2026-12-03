<?php

namespace Tests\Feature\LeaguePlans;

use App\Models\LeaguePlan;

class OccupiedLeaguePlan extends LeaguePlan
{
    protected $table = 'league_plans';

    public function occupied(): int
    {
        return 2;
    }
}
