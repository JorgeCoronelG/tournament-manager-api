<?php

namespace App\Core\Classes;

use App\Core\Enum\MatchStatus;
use App\Models\GameMatch;

/**
 * Datos de sanciones de los partidos de un torneo, calculados una sola vez para todos ellos.
 */
class MatchSanctionFlags
{
    /**
     * @param  list<int>  $competing  Inscripciones que siguen en competencia
     * @param  array<int, int>  $counts  Sanciones sin quitar por id de partido
     */
    public function __construct(
        private array $competing = [],
        private array $counts = [],
    ) {}

    /**
     * Finalizado y con al menos un equipo que sigue en competencia.
     */
    public function canSanction(GameMatch $match): bool
    {
        return $match->status === MatchStatus::PLAYED
            && ($this->isCompeting($match->home_registration_id) || $this->isCompeting($match->away_registration_id));
    }

    public function isCompeting(?int $registrationId): bool
    {
        return $registrationId !== null && in_array($registrationId, $this->competing, true);
    }

    public function count(GameMatch $match): int
    {
        return $this->counts[$match->id] ?? 0;
    }
}
