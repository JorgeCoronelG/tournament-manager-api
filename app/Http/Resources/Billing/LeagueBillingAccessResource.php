<?php

namespace App\Http\Resources\Billing;

use App\Core\Enum\BillingAccessState;
use App\Data\Billing\BillingAccessData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property array{state: BillingAccessState, tournaments: list<array{id: int, name: string, access: BillingAccessData}>, grace_days: int, contact: string|null} $resource
 */
class LeagueBillingAccessResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'state' => $this->resource['state']->value,
            'tournaments' => array_map(fn (array $tournament): array => [
                'id' => $tournament['id'],
                'name' => $tournament['name'],
                'state' => $tournament['access']->state->value,
                'blocked_from' => $tournament['access']->blockedFrom?->toDateString(),
            ], $this->resource['tournaments']),
            'grace_days' => $this->resource['grace_days'],
            'contact' => $this->resource['contact'],
        ];
    }
}
