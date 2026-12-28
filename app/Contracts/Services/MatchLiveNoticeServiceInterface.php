<?php

namespace App\Contracts\Services;

use App\Models\GameMatch;
use App\Models\MatchEvent;

/**
 * Avisos push del partido en vivo a los jugadores activos y al delegado de los dos equipos (nunca al árbitro del
 * partido). Se mandan después de responder, para no detener el envío del celular del árbitro.
 */
interface MatchLiveNoticeServiceInterface
{
    public function started(GameMatch $match): void;

    /**
     * Un aviso por gol con el marcador del momento. Si llegan varios juntos (el árbitro recuperó la señal), solo el
     * último, que ya trae el marcador completo.
     *
     * @param  list<MatchEvent>  $goals
     */
    public function goals(GameMatch $match, array $goals): void;

    public function redCard(GameMatch $match, MatchEvent $card): void;

    public function finished(GameMatch $match, int $homeScore, int $awayScore, ?int $homePenalties, ?int $awayPenalties): void;
}
