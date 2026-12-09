<?php

namespace App\Http\Resources\Billing;

use App\Data\Billing\BillingAccessData;
use App\Data\Billing\PeriodData;
use App\Models\Tournament;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array{tournament: Tournament, periods: list<PeriodData>, standings: array<int, array{overdue: bool, blocked_from: string|null}>, billing_access: BillingAccessData} $resource
 */
class LeagueTournamentBillingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $tournament = $this->resource['tournament'];
        $row = fn (PeriodData $period): array => (new LeagueBillingPeriodResource(
            ['tournament' => $tournament, 'period' => $period] + ($this->resource['standings'][$period->id ?? 0] ?? [])
        ))->toArray($request);
        $periods = collect($this->resource['periods']);
        $next = $periods->firstWhere('status', PeriodData::UPCOMING);

        return [
            'tournament' => ['id' => $tournament->id, 'name' => $tournament->name],
            'plan_name' => $tournament->plan_name,
            'max_teams' => $tournament->max_teams,
            'monthly_price' => $tournament->monthly_price,
            'discount' => $tournament->discount_percentage === null ? null : [
                'name' => $tournament->discount_name,
                'percentage' => $tournament->discount_percentage,
                'duration_type' => $tournament->discount_duration_type,
                'duration_months' => $tournament->discount_duration_months,
            ],
            'periods' => $periods->where('status', PeriodData::STARTED)->map($row)->values()->all(),
            'next_period' => $next === null ? null : $row($next),
            'billing_access' => $this->resource['billing_access']->toArray(),
        ];
    }
}
