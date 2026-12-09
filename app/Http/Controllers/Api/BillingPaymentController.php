<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\BillingPaymentServiceInterface;
use App\Core\BaseApiController;
use App\Data\Billing\PeriodData;
use App\Http\Requests\Billing\StoreBillingPaymentRequest;
use App\Http\Resources\Billing\BillingPeriodResource;
use App\Models\BillingPeriod;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class BillingPaymentController extends BaseApiController
{
    public function __construct(protected BillingPaymentServiceInterface $paymentService) {}

    public function store(StoreBillingPaymentRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $periods = $this->paymentService->markAsPaid(
            $request->periodIds(),
            $request->paidOn(),
            $request->paymentMethod(),
            $request->note(),
            $actor
        );

        return $this->showAll(BillingPeriodResource::collection(
            $periods->toBase()->map(fn (BillingPeriod $period) => PeriodData::fromModel($period))
        ));
    }

    public function destroy(Tournament $tournament, BillingPeriod $period): JsonResponse
    {
        return $this->showOne(new BillingPeriodResource(PeriodData::fromModel($this->paymentService->undo($period))));
    }
}
