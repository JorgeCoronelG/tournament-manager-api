<?php

namespace App\Http\Resources\Plans;

use App\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Plan $resource
 */
class PlanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'max_teams' => $this->resource->max_teams,
            'monthly_price' => $this->resource->monthly_price,
            'is_active' => $this->resource->is_active,
            'in_use' => $this->resource->isInUse(),
            'leagues_count' => $this->resource->leaguesCount(),
            'tournaments_count' => $this->resource->tournamentsCount(),
            'created_at' => $this->resource->created_at,
        ];
    }
}
