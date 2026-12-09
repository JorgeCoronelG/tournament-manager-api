<?php

namespace App\Http\Resources\Billing;

use App\Data\Billing\PeriodData;
use App\Models\Tournament;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Próximo cobro como lo ve la liga. Los campos se listan uno a uno: aquí no entra nada de pagos ni datos internos.
 *
 * @property array{tournament: Tournament, period: PeriodData} $resource
 */
class LeagueUpcomingBillingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        ['tournament' => $tournament, 'period' => $period] = $this->resource;

        return [
            'tournament' => ['id' => $tournament->id, 'name' => $tournament->name],
            'plan_name' => $tournament->plan_name,
            'max_teams' => $tournament->max_teams,
            'number' => $period->number,
            'starts_on' => $period->startsOn->toDateString(),
            'ends_on' => $period->endsOn->toDateString(),
            'list_price' => $period->listPrice,
            'discount_name' => $period->discount['name'] ?? null,
            'discount_percentage' => $period->discount['percentage'] ?? null,
            // La duración sale del torneo y solo se muestra si el periodo tiene descuento.
            'discount_duration_type' => $period->discount === null ? null : $tournament->discount_duration_type,
            'discount_duration_months' => $period->discount === null ? null : $tournament->discount_duration_months,
            'discount_amount' => $period->discountAmount,
            'amount' => $period->amount,
        ];
    }
}
