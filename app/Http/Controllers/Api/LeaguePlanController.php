<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\LeaguePlanServiceInterface;
use App\Core\BaseApiController;
use App\Http\Requests\LeaguePlans\StoreLeaguePlanRequest;
use App\Http\Requests\LeaguePlans\UpdateLeaguePlanRequest;
use App\Http\Resources\LeaguePlans\LeaguePlanResource;
use App\Models\League;
use App\Models\LeaguePlan;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class LeaguePlanController extends BaseApiController
{
    public function __construct(protected LeaguePlanServiceInterface $leaguePlanService) {}

    public function index(League $league): JsonResponse
    {
        return $this->showAll(LeaguePlanResource::collection($this->leaguePlanService->findByLeague($league)));
    }

    public function store(StoreLeaguePlanRequest $request, League $league): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $leaguePlan = $this->leaguePlanService->assign($league, $request->integer('plan_id'), $request->integer('quantity'), $actor);

        return $this->showOne(new LeaguePlanResource($leaguePlan), Response::HTTP_CREATED);
    }

    public function update(UpdateLeaguePlanRequest $request, League $league, LeaguePlan $leaguePlan): JsonResponse
    {
        return $this->showOne(new LeaguePlanResource($this->leaguePlanService->changeQuantity($leaguePlan, $request->integer('quantity'))));
    }

    public function destroy(League $league, LeaguePlan $leaguePlan): Response
    {
        $this->leaguePlanService->remove($leaguePlan);

        return $this->noContentResponse();
    }
}
