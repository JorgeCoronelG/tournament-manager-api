<?php

namespace App\Http\Resources\LeaguePlans;

use App\Models\LeaguePlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property LeaguePlan $resource
 */
class LeaguePlanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $occupied = $this->resource->occupied();

        return [
            'id' => $this->resource->id,
            'league_id' => $this->resource->league_id,
            'plan_id' => $this->resource->plan_id,
            'plan_name' => $this->resource->plan_name,
            'max_teams' => $this->resource->max_teams,
            'monthly_price' => $this->resource->monthly_price,
            'quantity' => $this->resource->quantity,
            'occupied' => $occupied,
            'available' => $this->resource->quantity - $occupied,
            'created_at' => $this->resource->created_at,
            // Fecha en que se pactó: distingue asignaciones iguales.
            'pactado_at' => $this->resource->created_at?->format('Y-m-d'),
        ];
    }
}
