<?php

namespace App\Http\Resources\Tournaments;

use App\Contracts\Services\TournamentBillingAccessServiceInterface;
use App\Data\Billing\BillingAccessData;
use App\Models\Tournament;

trait IncludesBillingAccess
{
    /**
     * Los listados lo precargan en lote; para un solo torneo se calcula aquí.
     */
    private function billingAccess(Tournament $tournament): BillingAccessData
    {
        $loaded = $tournament->relationLoaded('billingAccess') ? $tournament->getRelation('billingAccess') : null;

        return $loaded instanceof BillingAccessData
            ? $loaded
            : app(TournamentBillingAccessServiceInterface::class)->forTournament($tournament);
    }
}
