<?php

namespace App\Contracts\Services;

use App\Core\Classes\ListQuery;
use App\Core\Classes\MatchSanctionFlags;
use App\Core\Enum\SanctionOrigin;
use App\Data\Sanctions\SanctionData;
use App\Exceptions\CustomErrorException;
use App\Models\GameMatch;
use App\Models\Sanction;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/**
 * Sanciones de un torneo desde el panel.
 */
interface SanctionServiceInterface
{
    /**
     * Activas o historial, la más reciente primero.
     *
     * @return LengthAwarePaginator<int, Sanction>
     */
    public function paginate(Tournament $tournament, ListQuery $query, bool $history, ?int $registrationId, ?SanctionOrigin $origin, ?string $search): LengthAwarePaginator;

    /**
     * Los dos equipos del partido con sus jugadores; un equipo que ya no juega va sin jugadores.
     *
     * @return list<array{registration_id: int, team_name: string, logo_url: string|null, can_play: bool, players: list<array<string, mixed>>}>
     *
     * @throws CustomErrorException
     */
    public function sanctionablePlayers(Tournament $tournament, GameMatch $match): array;

    /**
     * @throws CustomErrorException
     */
    public function create(Tournament $tournament, GameMatch $match, int $playerId, SanctionData $data, User $actor): Sanction;

    /**
     * @throws CustomErrorException
     * @throws ValidationException
     */
    public function update(Tournament $tournament, Sanction $sanction, SanctionData $data): Sanction;

    /**
     * Quita una sanción activa; se conserva en el historial.
     *
     * @throws CustomErrorException
     */
    public function lift(Tournament $tournament, Sanction $sanction, string $reason, User $actor): Sanction;

    /**
     * Qué partidos del torneo permiten sancionar y cuántas sanciones tiene cada uno.
     */
    public function matchFlags(Tournament $tournament): MatchSanctionFlags;
}
