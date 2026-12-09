<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\BillingAdjustmentServiceInterface;
use App\Core\BaseApiController;
use App\Data\Billing\PeriodData;
use App\Http\Requests\Billing\AdjustBillingPeriodRequest;
use App\Http\Resources\Billing\BillingPeriodResource;
use App\Models\BillingPeriod;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class BillingAdjustmentController extends BaseApiController
{
    public function __construct(protected BillingAdjustmentServiceInterface $adjustmentService) {}

    public function update(AdjustBillingPeriodRequest $request, Tournament $tournament, BillingPeriod $period): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $period = $this->adjustmentService->adjust($period, $request->percentage(), $request->reason(), $actor);

        return $this->showOne(new BillingPeriodResource(PeriodData::fromModel($period)));
    }

    public function destroy(Tournament $tournament, BillingPeriod $period): JsonResponse
    {
        return $this->showOne(new BillingPeriodResource(PeriodData::fromModel($this->adjustmentService->removeAdjustment($period))));
    }
}
