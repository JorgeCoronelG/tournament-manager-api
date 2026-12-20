<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\RosterServiceInterface;
use App\Core\BaseApiController;
use App\Http\Resources\Rosters\PlayerRosterRequestResource;
use App\Models\Roster;
use App\Models\User;
use App\Notifications\RosterRequestAnsweredNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * App móvil, rol Jugador: sus solicitudes de plantilla pendientes y la respuesta (aceptar o rechazar).
 */
class PlayerRosterRequestController extends BaseApiController
{
    public function __construct(protected RosterServiceInterface $rosterService) {}

    public function index(Request $request): JsonResponse
    {
        return $this->successResponse(
            ['data' => PlayerRosterRequestResource::collection($this->rosterService->pendingRequestsOf($this->actor($request)))],
            Response::HTTP_OK
        );
    }

    public function accept(Request $request, Roster $roster): JsonResponse
    {
        return $this->respond($this->notifyManager($this->rosterService->accept($roster, $this->actor($request)), true));
    }

    public function reject(Request $request, Roster $roster): JsonResponse
    {
        return $this->respond($this->notifyManager($this->rosterService->reject($roster, $this->actor($request)), false));
    }

    private function respond(Roster $roster): JsonResponse
    {
        return $this->showOne(new PlayerRosterRequestResource($roster->load([
            'registration' => fn ($registration) => $registration->withTrashed()->with('team'),
            'tournament.league',
            'requestedBy',
        ])));
    }

    /**
     * Push al delegado del equipo con la respuesta del jugador.
     */
    private function notifyManager(Roster $roster, bool $accepted): Roster
    {
        $roster->load([
            'registration' => fn ($registration) => $registration->withTrashed()->with(['team' => fn ($team) => $team->withTrashed()]),
            'player.user',
        ]);
        $managerId = $roster->registration?->team?->manager_user_id;
        $manager = $managerId === null ? null : User::query()->find($managerId);
        $manager?->notify(new RosterRequestAnsweredNotification($roster, $accepted));

        return $roster;
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
