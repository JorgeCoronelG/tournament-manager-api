<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlansSeeder extends Seeder
{
    /** @var list<array{0: int, 1: int}> Tope de equipos y precio mensual en MXN. */
    private const PLANS = [
        [8, 249], [12, 329], [16, 399], [24, 499], [32, 599], [40, 699], [48, 799], [56, 899], [64, 999],
    ];

    /**
     * Planes iniciales. Seguro en producción: solo crea los que faltan (por nombre) y nunca modifica uno existente.
     * No está en DatabaseSeeder; se corre a mano: `php artisan db:seed --class=PlansSeeder`.
     */
    public function run(): void
    {
        foreach (self::PLANS as [$teams, $price]) {
            Plan::query()->firstOrCreate(
                ['name' => "Hasta {$teams} equipos"],
                ['max_teams' => $teams, 'monthly_price' => $price]
            );
        }
    }
}
