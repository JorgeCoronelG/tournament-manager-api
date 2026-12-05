<?php

namespace App\Http\Resources\Billing;

use App\Data\Billing\PeriodData;
use App\Models\Tournament;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array{tournament: Tournament, period: PeriodData} $resource
 */
class BillingRowResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $tournament = $this->resource['tournament'];

        $period = $this->resource['period'];
        $row = [
            'league' => ['id' => $tournament->league_id, 'name' => $tournament->league?->name],
            'tournament' => ['id' => $tournament->id, 'name' => $tournament->name, 'status' => $tournament->status],
            'plan_name' => $tournament->plan_name,
            ...(new BillingPeriodResource($period))->toArray($request),
        ];

        // Nombre y porcentaje son los del periodo; la duración se toma del torneo.
        if ($period->discount !== null) {
            $row['discount'] = $period->discount + [
                'duration_type' => $tournament->discount_duration_type,
                'duration_months' => $tournament->discount_duration_months,
            ];
        }

        return $row;
    }
}
