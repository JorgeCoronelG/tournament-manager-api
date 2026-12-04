<?php

namespace App\Http\Resources\Discounts;

use App\Models\Discount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * @property Discount $resource
 */
class DiscountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Fuera del listado los conteos no vienen precargados: se cargan una vez y los reutiliza in_use.
        $missing = array_values(array_filter(
            ['leaguePlans', 'tournaments'],
            fn (string $relation) => ! array_key_exists(Str::snake($relation).'_count', $this->resource->getAttributes())
        ));

        // loadCount consulta aunque no se le pida nada.
        if ($missing !== []) {
            $this->resource->loadCount($missing);
        }

        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'percentage' => $this->resource->percentage,
            'duration_type' => $this->resource->duration_type,
            'duration_months' => $this->resource->duration_months,
            'is_active' => $this->resource->is_active,
            'in_use' => $this->resource->isInUse(),
            'plans_count' => $this->resource->plansCount(),
            'tournaments_count' => $this->resource->tournamentsCount(),
            'created_at' => $this->resource->created_at,
        ];
    }
}
