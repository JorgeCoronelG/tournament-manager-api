<?php

namespace App\Contracts\Repositories;

use App\Core\Enum\BlockedIdentityReason;
use App\Models\GameMatch;
use App\Models\League;
use App\Models\Roster;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Lo que toca la eliminación de una cuenta. La vista previa y la eliminación usan las mismas consultas para que
 * coincidan.
 */
interface AccountDeletionRepositoryInterface
{
    public function lockUser(int $userId): User;

    /**
     * Ligas que administra; mientras tenga alguna no se puede eliminar.
     *
     * @return Collection<int, League>
     */
    public function administeredLeagues(User $user): Collection;

    /**
     * Torneos de esas ligas con periodos sin pagar o que aún no terminan. Cada uno trae `pending_periods` y
     * `open_periods`.
     *
     * @param  Collection<int, League>  $leagues
     * @return Collection<int, Tournament>
     */
    public function tournamentsWithOpenBilling(Collection $leagues): Collection;

    /**
     * Plantillas activas en torneos en curso o en liguilla: conservan su lugar y dorsal.
     *
     * @return Collection<int, Roster>
     */
    public function retainedRosters(User $user): Collection;

    /**
     * Plantillas activas en torneos en planeación: se liberan.
     *
     * @return Collection<int, Roster>
     */
    public function releasableRosters(User $user): Collection;

    /**
     * Solicitudes pendientes que recibió como jugador o que envió como delegado.
     */
    public function countPendingRequests(User $user): int;

    /**
     * @return Collection<int, Team>
     */
    public function managedTeams(User $user): Collection;

    /**
     * Partidos programados sin jugar que tiene asignados, de ahora en adelante o sin fecha.
     *
     * @return Collection<int, GameMatch>
     */
    public function upcomingMatches(User $user): Collection;

    /**
     * Vetos sin levantar y sanciones sin cumplir, una entrada por liga y motivo.
     *
     * @return list<array{league_id: int, reason: BlockedIdentityReason}>
     */
    public function activePenalties(User $user): array;

    /**
     * @param  Collection<int, Roster>  $rosters
     */
    public function releaseRosters(Collection $rosters): void;

    public function cancelPendingRequests(User $user): void;

    /**
     * @param  Collection<int, Team>  $teams
     */
    public function clearManager(Collection $teams): void;

    /**
     * @param  Collection<int, GameMatch>  $matches
     */
    public function clearReferee(Collection $matches): void;

    public function deactivateReferee(User $user): void;

    /**
     * Vacía los datos personales de `users` y `players` y elimina (soft delete) al usuario.
     */
    public function anonymize(User $user): void;
}
