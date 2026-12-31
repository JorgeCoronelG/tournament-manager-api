<?php

namespace App\Contracts\Services;

use App\Core\Enum\WalkoverCause;
use App\Models\GameMatch;

/**
 * Único camino para guardar o anular el resultado de un partido (fase regular, liguilla y default): en la misma
 * transacción actualiza las sanciones.
 */
interface MatchOutcomeServiceInterface
{
    /**
     * Sin marcador, anula el resultado.
     */
    public function setResult(GameMatch $match, ?int $homeScore, ?int $awayScore, ?int $homePenalties = null, ?int $awayPenalties = null): GameMatch;

    public function markWalkover(GameMatch $match, int $homeScore, int $awayScore, int $loserRegistrationId, WalkoverCause $cause, ?int $userId, ?string $reason): GameMatch;
}
