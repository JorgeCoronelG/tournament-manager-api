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
class TournamentBillingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $tournament = $this->resource['tournament'];
        $periods = collect($this->resource['periods']);
        $started = $periods->where('status', PeriodData::STARTED);
        $next = $periods->firstWhere('status', PeriodData::UPCOMING);

        return [
            'plan_name' => $tournament->plan_name,
            'monthly_price' => $tournament->monthly_price,
            'discount' => $tournament->discount_percentage === null ? null : [
                'name' => $tournament->discount_name,
                'percentage' => $tournament->discount_percentage,
                'duration_type' => $tournament->discount_duration_type,
                'duration_months' => $tournament->discount_duration_months,
            ],
            'started_count' => $started->count(),
            'total_amount_to_date' => round(array_sum($started->map(fn (PeriodData $period): float => $period->amount)->all()), 2),
            'next_period' => $next === null ? null : ['starts_on' => $next->startsOn->toDateString(), 'amount' => $next->amount],
            // El periodo por iniciar no está guardado: no tiene vencimiento.
            'periods' => $periods->map(fn (PeriodData $period): array => (new BillingPeriodResource($period))->toArray($request)
                + ($this->resource['standings'][$period->id ?? 0] ?? []))->values()->all(),
            'billing_access' => $this->resource['billing_access']->toArray(),
        ];
    }
}
