<?php

namespace App\Contracts\Services;

/**
 * Recordatorios push 3 días y 1 día antes de un partido, para jugadores, delegados y el árbitro asignado.
 */
interface MatchReminderServiceInterface
{
    /**
     * Manda los recordatorios de hoy. Se puede repetir: lo ya enviado no se vuelve a mandar.
     *
     * @return int Recordatorios enviados (uno por persona, rol y día de juego)
     */
    public function send(): int;
}
