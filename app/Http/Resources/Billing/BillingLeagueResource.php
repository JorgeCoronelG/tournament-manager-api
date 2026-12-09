<?php

namespace App\Http\Resources\Billing;

use App\Models\League;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Opción del filtro de liga.
 *
 * @property League $resource
 */
class BillingLeagueResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            // Una liga eliminada no está activa aunque conserve ese estado.
            'is_active' => $this->resource->isActive() && ! $this->resource->trashed(),
        ];
    }
}
