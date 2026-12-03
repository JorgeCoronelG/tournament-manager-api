<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\PlanServiceInterface;
use App\Core\BaseApiController;
use App\Core\Classes\ListQuery;
use App\Http\Requests\Plans\DuplicatePlanRequest;
use App\Http\Requests\Plans\SavePlanRequest;
use App\Http\Requests\Plans\UpdatePlanStatusRequest;
use App\Http\Resources\Plans\PlanResource;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PlanController extends BaseApiController
{
    public function __construct(protected PlanServiceInterface $planService) {}

    public function index(Request $request): JsonResponse
    {
        $plans = $this->planService->paginateCatalog(
            ListQuery::fromRequest($request),
            $this->parseSearch($request),
            $this->parseBool($request, 'is_active')
        );

        return $this->showAll(PlanResource::collection($plans));
    }

    public function store(SavePlanRequest $request): JsonResponse
    {
        return $this->showOne(new PlanResource($this->planService->createPlan($request->toData())), Response::HTTP_CREATED);
    }

    public function show(Plan $plan): JsonResponse
    {
        return $this->showOne(new PlanResource($plan));
    }

    public function update(SavePlanRequest $request, Plan $plan): JsonResponse
    {
        return $this->showOne(new PlanResource($this->planService->updatePlan($plan, $request->toData())));
    }

    public function updateStatus(UpdatePlanStatusRequest $request, Plan $plan): JsonResponse
    {
        return $this->showOne(new PlanResource($this->planService->changeStatus($plan, $request->boolean('is_active'))));
    }

    public function duplicate(DuplicatePlanRequest $request, Plan $plan): JsonResponse
    {
        return $this->showOne(new PlanResource($this->planService->duplicate($plan, $request->planName())), Response::HTTP_CREATED);
    }
}
