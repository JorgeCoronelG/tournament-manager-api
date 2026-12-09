<?php

namespace App\Contracts\Services;

use App\Core\Enum\BillingAccessState;
use App\Data\Billing\BillingAccessData;
use App\Exceptions\CustomErrorException;
use App\Models\Tournament;
use Carbon\CarbonImmutable;

interface TournamentBillingAccessServiceInterface
{
    public function forTournament(Tournament $tournament): BillingAccessData;

    /**
     * Deja en cada torneo la relación `billingAccess`, con una sola consulta para todos.
     *
     * @param  array<array-key, Tournament>  $tournaments
     */
    public function attach(array $tournaments): void;

    /**
     * Torneos de la liga en gracia o suspendidos, del que se bloquea antes al último.
     *
     * @return array{state: BillingAccessState, tournaments: list<array{id: int, name: string, access: BillingAccessData}>, grace_days: int, contact: string|null}
     */
    public function forLeague(int $leagueId): array;

    /**
     * Impide a quien no es superadministrador seguir en un torneo suspendido.
     *
     * @throws CustomErrorException
     */
    public function assertNotSuspended(Tournament $tournament): void;

    /**
     * Lo mismo para varios torneos a la vez, con una sola consulta.
     *
     * @param  list<Tournament>  $tournaments
     *
     * @throws CustomErrorException
     */
    public function assertNoneSuspended(array $tournaments): void;

    /**
     * Impide activar torneos si alguno de la liga está suspendido.
     *
     * @throws CustomErrorException
     */
    public function assertLeagueCanActivate(int $leagueId): void;

    /**
     * Fecha del primer día bloqueado para un periodo pendiente que inicia en `$startsOn`.
     */
    public function blockedFrom(CarbonImmutable $startsOn, int $graceDays): CarbonImmutable;

    /**
     * Los periodos pendientes que iniciaron este día o antes están vencidos.
     */
    public function overdueCutoff(int $graceDays): CarbonImmutable;
}
