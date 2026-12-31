<?php

namespace App\Contracts\Services;

use App\Models\GameMatch;

/**
 * Avisos push del inicio y el final del partido a los jugadores activos y al delegado de los dos equipos (nunca al árbitro del
 * partido). Se mandan después de responder, para no detener el envío del celular del árbitro.
 */
interface MatchLiveNoticeServiceInterface
{
    public function started(GameMatch $match): void;

    public function finished(GameMatch $match, int $homeScore, int $awayScore, ?int $homePenalties, ?int $awayPenalties): void;
}
