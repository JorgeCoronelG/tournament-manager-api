<?php

namespace App\Contracts\Services;

use App\Models\Tournament;

interface BillingPeriodSyncServiceInterface
{
    /**
     * Crea los periodos iniciados que falten (hasta hoy o `finished_at`); nunca modifica ni borra los existentes.
     * Un torneo no facturable no genera nada. Devuelve cuántos creó.
     */
    public function syncTournament(Tournament $tournament): int;

    /**
     * Sincroniza todos los torneos facturables. El fallo de uno se reporta y no detiene a los demás.
     *
     * @return array{created: int, failed: int}
     */
    public function syncAll(): array;
}
