<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\SanctionServiceInterface;
use App\Core\BaseApiController;
use App\Core\Classes\ListQuery;
use App\Core\Enum\Message;
use App\Core\Enum\SanctionOrigin;
use App\Exceptions\CustomErrorException;
use App\Http\Requests\Sanctions\LiftSanctionRequest;
use App\Http\Requests\Sanctions\SaveSanctionRequest;
use App\Http\Requests\Sanctions\StoreSanctionRequest;
use App\Http\Resources\Sanctions\SanctionResource;
use App\Models\GameMatch;
use App\Models\League;
use App\Models\Sanction;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SanctionController extends BaseApiController
{
    private const VIEW_ACTIVE = 'active';

    private const VIEW_HISTORY = 'history';

    public function __construct(protected SanctionServiceInterface $sanctionService) {}

    public function index(Request $request, League $league, Tournament $tournament): JsonResponse
    {
        $view = $request->filled('view') ? $request->query('view') : self::VIEW_ACTIVE;

        if (! in_array($view, [self::VIEW_ACTIVE, self::VIEW_HISTORY], true)) {
            throw new CustomErrorException(Message::INVALID_QUERY_PARAMETER, Response::HTTP_BAD_REQUEST);
        }

        return $this->showAll(SanctionResource::collection($this->sanctionService->paginate(
            $tournament,
            ListQuery::fromRequest($request),
            $view === self::VIEW_HISTORY,
            $this->parseId($request, 'registration_id'),
            $this->parseEnum($request, 'origin', SanctionOrigin::class),
            $this->parseSearch($request)
        )));
    }

    public function players(League $league, Tournament $tournament, GameMatch $match): JsonResponse
    {
        return $this->successResponse(['teams' => $this->sanctionService->sanctionablePlayers($tournament, $match)], Response::HTTP_OK);
    }

    public function store(StoreSanctionRequest $request, League $league, Tournament $tournament, GameMatch $match): JsonResponse
    {
        $sanction = $this->sanctionService->create($tournament, $match, $request->playerId(), $request->toData(), $this->actor($request));

        return $this->showOne(new SanctionResource($sanction), Response::HTTP_CREATED);
    }

    public function update(SaveSanctionRequest $request, League $league, Tournament $tournament, Sanction $sanction): JsonResponse
    {
        return $this->showOne(new SanctionResource($this->sanctionService->update($tournament, $sanction, $request->toData())));
    }

    public function lift(LiftSanctionRequest $request, League $league, Tournament $tournament, Sanction $sanction): JsonResponse
    {
        return $this->showOne(new SanctionResource($this->sanctionService->lift($tournament, $sanction, $request->reason(), $this->actor($request))));
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
