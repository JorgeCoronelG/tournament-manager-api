<?php

namespace Tests\Feature\Billing;

use App\Contracts\Services\BillingPeriodSyncServiceInterface;
use App\Core\Enum\TournamentStatus;
use App\Models\BillingPeriod;
use App\Models\League;
use App\Models\Tournament;

trait InteractsWithBilling
{
    /**
     * Torneo en curso con plan y sus periodos ya generados.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function billedTournament(string $start, array $attributes = [], ?League $league = null): Tournament
    {
        $tournament = Tournament::factory()->create(['league_id' => $league?->id ?? League::factory(), 'start_date' => $start]);
        $tournament->forceFill($attributes + [
            'status' => TournamentStatus::IN_PROGRESS, 'plan_name' => 'Básico', 'max_teams' => 8, 'monthly_price' => 399,
        ])->save();
        app(BillingPeriodSyncServiceInterface::class)->syncTournament($tournament);

        return $tournament;
    }

    private function periodOf(Tournament $tournament, int $number = 1): BillingPeriod
    {
        return $tournament->billingPeriods()->where('number', $number)->firstOrFail();
    }
}
