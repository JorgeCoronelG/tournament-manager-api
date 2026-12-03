<?php

namespace Database\Factories;

use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaguePlan>
 */
class LeaguePlanFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'league_id' => League::factory(),
            'plan_id' => Plan::factory(),
            'quantity' => 1,
            'plan_name' => 'Plan de prueba',
            'max_teams' => 16,
            'monthly_price' => 399,
        ];
    }
}
