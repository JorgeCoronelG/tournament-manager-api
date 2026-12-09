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
            // El id apunta al catálogo; lo demás es la copia pactada.
            'discount' => $this->resource->discount_name === null ? null : [
                'id' => $this->resource->discount_id,
                'name' => $this->resource->discount_name,
                'percentage' => $this->resource->discount_percentage,
                'duration_type' => $this->resource->discount_duration_type,
                'duration_months' => $this->resource->discount_duration_months,
            ],
            'discount_uses' => $this->resource->discount_uses,
            'discount_available' => $this->resource->hasDiscountAvailable(),
            'created_at' => $this->resource->created_at,
            // Fecha en que se pactó: distingue asignaciones iguales.
            'pactado_at' => $this->resource->created_at?->format('Y-m-d'),
        ];
    }
}
