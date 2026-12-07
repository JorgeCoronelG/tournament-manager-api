<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\BillingServiceInterface;
use App\Core\BaseApiController;
use App\Http\Requests\Billing\LeagueBillingRequest;
use App\Http\Resources\Billing\BillingTournamentResource;
use App\Http\Resources\Billing\LeagueBillingPeriodResource;
use App\Http\Resources\Billing\LeagueTournamentBillingResource;
use App\Models\League;
use App\Models\Tournament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Facturación de una liga, solo lectura.
 */
class LeagueBillingController extends BaseApiController
{
    public function __construct(protected BillingServiceInterface $billingService) {}

    public function index(LeagueBillingRequest $request, League $league): JsonResponse
    {
        $month = $request->month();
        $billing = $this->billingService->month(
            $month,
            $league->id,
            $request->tournamentId(),
            $request->paymentStatus(),
            $request->perPage(),
            $request->sort(),
            $request->direction()
        );

        return $this->successResponse([
            'month' => $month->format('Y-m'),
            ...$this->getPaginationCollection(LeagueBillingPeriodResource::collection($billing['rows'])),
            'totals' => $billing['totals'],
        ], Response::HTTP_OK);
    }

    public function tournaments(League $league): JsonResponse
    {
        return $this->showAll(BillingTournamentResource::collection($this->billingService->tournamentOptions($league->id)));
    }

    public function show(League $league, Tournament $tournament): JsonResponse
    {
        return $this->showOne(new LeagueTournamentBillingResource($this->billingService->tournament($tournament)));
    }
}
