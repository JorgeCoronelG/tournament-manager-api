<?php

namespace App\Http\Middleware;

use App\Contracts\Services\TournamentBillingAccessServiceInterface;
use App\Core\Enum\TournamentStatus;
use App\Exceptions\CustomErrorException;
use App\Models\GameMatch;
use App\Models\League;
use App\Models\Tournament;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bloquea al encargado de liga las rutas de un torneo suspendido por pagos. Finalizarlo siempre se permite.
 * En las rutas con {match} el torneo es el del partido. Las que no tienen ninguno de los dos pasan sin comprobar nada.
 */
class TournamentBilling
{
    public const STATUS_ROUTE = 'leagues.tournaments.status';

    public function __construct(protected TournamentBillingAccessServiceInterface $billingAccess) {}

    /**
     * @param  Closure(Request): (Response)  $next
     *
     * @throws CustomErrorException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $tournament = $request->route('tournament') ?? $this->tournamentOfMatch($request);
        $finishing = $request->routeIs(self::STATUS_ROUTE) && $request->input('status') === TournamentStatus::FINISHED->value;

        if ($tournament instanceof Tournament && ! $finishing && ! $request->user()?->isSuperAdmin()) {
            $this->billingAccess->assertNotSuspended($tournament);
        }

        return $next($request);
    }

    /**
     * Un partido de otra liga no se evalúa: el servicio responde 404 sin revelar sus pagos.
     */
    private function tournamentOfMatch(Request $request): ?Tournament
    {
        $match = $request->route('match');
        $league = $request->route('league');

        if (! $match instanceof GameMatch || ! $league instanceof League) {
            return null;
        }

        return $match->tournament?->league_id === $league->id ? $match->tournament : null;
    }
}
