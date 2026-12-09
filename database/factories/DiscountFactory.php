<?php

namespace Database\Factories;

use App\Core\Enum\DiscountDuration;
use App\Models\Discount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Discount>
 */
class DiscountFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Descuento '.$this->faker->unique()->numberBetween(1, 100000),
            'percentage' => 50,
            'duration_type' => DiscountDuration::MONTHS,
            'duration_months' => 1,
        ];
    }
}
