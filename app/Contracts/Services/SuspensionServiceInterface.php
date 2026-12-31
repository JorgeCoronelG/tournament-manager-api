<?php

namespace App\Contracts\Services;

use Carbon\CarbonInterface;

/**
 * Quién está suspendido en un torneo. Es la única regla de vigencia para el árbitro, el delegado, el jugador y los avisos.
 */
interface SuspensionServiceInterface
{
    /**
     * Suspendidos del torneo en una fecha (hoy si no se indica), por id de jugador. Con `$matchId` no cuentan las
     * sanciones que nacieron en ese partido: si se repite, el jugador puede jugarlo.
     *
     * `matches_left` suma lo que falta de todas las que tiene; null si alguna es por meses o por todo el torneo.
     *
     * @param  array<array-key, int>  $playerIds
     * @return array<int, array{type: string, matches_left: int|null, ends_on: string|null}>
     */
    public function suspended(int $tournamentId, array $playerIds, ?CarbonInterface $on = null, ?int $matchId = null): array;
}
