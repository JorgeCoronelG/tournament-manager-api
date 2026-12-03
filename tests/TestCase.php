<?php

namespace Tests;

use App\Models\LeaguePlan;
use App\Models\Tournament;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * «Hoy» de todas las pruebas. Los escenarios usan fechas fijas (partidos en noviembre, liguillas en diciembre):
     * con el reloj real, una prueba que hoy pasa dejaría de hacerlo cuando esas fechas queden atrás o caigan en la
     * semana actual. Una prueba que necesite otro día puede llamar a travelTo(); el reloj se restablece al terminar.
     */
    protected const FIXED_NOW = '2026-10-26 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::FIXED_NOW);
    }

    /**
     * Body para activar el torneo: le asigna a su liga un plan amplio y lo elige.
     *
     * @return array{status: string, league_plan_id: int}
     */
    protected function activation(Tournament $tournament): array
    {
        $leaguePlan = LeaguePlan::factory()->create(['league_id' => $tournament->league_id, 'quantity' => 50, 'max_teams' => 200]);

        return ['status' => 'in_progress', 'league_plan_id' => $leaguePlan->id];
    }
}
