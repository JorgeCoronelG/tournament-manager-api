<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\BillingServiceInterface;
use App\Core\BaseApiController;
use App\Http\Requests\Billing\BillingTournamentsRequest;
use App\Http\Requests\Billing\MonthlyBillingRequest;
use App\Http\Requests\Billing\UpcomingBillingRequest;
use App\Http\Resources\Billing\BillingLeagueResource;
use App\Http\Resources\Billing\BillingRowResource;
use App\Http\Resources\Billing\BillingTournamentResource;
use App\Http\Resources\Billing\LeagueUpcomingBillingResource;
use App\Http\Resources\Billing\TournamentBillingResource;
use App\Http\Resources\Billing\UpcomingBillingResource;
use App\Models\League;
use App\Models\Tournament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class BillingController extends BaseApiController
{
    public function __construct(protected BillingServiceInterface $billingService) {}

    public function index(MonthlyBillingRequest $request): JsonResponse
    {
        $month = $request->month();
        $billing = $this->billingService->month(
            $month,
            $request->leagueId(),
            $request->tournamentId(),
            $request->paymentStatus(),
            $request->perPage(),
            $request->sort(),
            $request->direction(),
            $request->overdueOnly()
        );

        return $this->successResponse([
            'month' => $month->format('Y-m'),
            ...$this->getPaginationCollection(BillingRowResource::collection($billing['rows'])),
            'totals' => $billing['totals'],
        ], Response::HTTP_OK);
    }

    public function leagues(): JsonResponse
    {
        return $this->showAll(BillingLeagueResource::collection($this->billingService->leagueOptions()));
    }

    public function tournaments(BillingTournamentsRequest $request): JsonResponse
    {
        return $this->showAll(BillingTournamentResource::collection(
            $this->billingService->tournamentOptions($request->integer('league_id'))
        ));
    }

    public function upcoming(UpcomingBillingRequest $request): JsonResponse
    {
        $upcoming = $this->billingService->upcomingCharges($request->leagueId(), $request->tournamentId());

        return $this->successResponse([
            'data' => UpcomingBillingResource::collection($upcoming['rows'])->resolve($request),
            'totals' => $upcoming['totals'],
        ], Response::HTTP_OK);
    }

    public function leagueUpcoming(Request $request, League $league): JsonResponse
    {
        $upcoming = $this->billingService->leagueUpcomingCharges($league->id);

        return $this->successResponse([
            'data' => LeagueUpcomingBillingResource::collection($upcoming['rows'])->resolve($request),
            'totals' => $upcoming['totals'],
        ], Response::HTTP_OK);
    }

    public function show(Tournament $tournament): JsonResponse
    {
        return $this->showOne(new TournamentBillingResource($this->billingService->tournament($tournament)));
    }
}
