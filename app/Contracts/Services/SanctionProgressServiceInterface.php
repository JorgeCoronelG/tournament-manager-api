<?php

namespace App\Contracts\Services;

use App\Models\GameMatch;
use App\Models\Sanction;
use App\Models\Tournament;

/**
 * Avance de las sanciones: cuál le toca cumplir a cada jugador, qué partidos cuentan, las automáticas por tarjetas y el
 * cierre del torneo. Todo se puede repetir sin duplicar.
 */
interface SanctionProgressServiceInterface
{
    /**
     * Recalcula la fila de sanciones de un jugador en un torneo: la primera sin terminar es la vigente y las demás esperan.
     * Con `$played`, ese partido se suma a la sanción que esté cumpliendo, si le corresponde.
     */
    public function settle(int $playerId, int $tournamentId, ?GameMatch $played = null): void;

    /**
     * Si la sanción estaba vigente, la siguiente empieza hoy. Se llama al quitarla o al terminarla antes de tiempo.
     */
    public function startNextToday(Sanction $closed): void;

    /**
     * Un partido acaba de pasar a jugado: cuenta para los suspendidos de los dos equipos.
     */
    public function matchPlayed(GameMatch $match): void;

    /**
     * Se anuló el resultado de un partido: deja de contar como cumplido.
     */
    public function matchCleared(GameMatch $match): void;

    /**
     * Crea, quita o reactiva las sanciones automáticas según las tarjetas del partido. Solo si ya está jugado.
     */
    public function syncCards(GameMatch $match): void;

    /**
     * El torneo terminó: cierra todas las sanciones activas.
     */
    public function closeTournament(Tournament $tournament): void;

    /**
     * Cierra las de meses que ya vencieron y arranca la siguiente.
     *
     * @return int Jugadores actualizados
     */
    public function settleDue(): int;
}
