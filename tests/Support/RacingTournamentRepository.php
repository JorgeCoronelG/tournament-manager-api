<?php

namespace Tests\Support;

use App\Models\League;
use App\Repositories\TournamentRepository;
use Closure;

/**
 * Simula otra activación que se confirma mientras esta espera el bloqueo de la liga: ejecuta una vez $beforeLock
 * justo antes de obtenerlo.
 */
class RacingTournamentRepository extends TournamentRepository
{
    public static ?Closure $beforeLock = null;

    public function lockLeague(int $leagueId): League
    {
        if (self::$beforeLock !== null) {
            $hook = self::$beforeLock;
            self::$beforeLock = null;
            $hook();
        }

        return parent::lockLeague($leagueId);
    }
}
