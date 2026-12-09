<?php

namespace App\Http\Resources\Billing;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * Un próximo cobro: la fila de facturación sin estado, porque todavía no existe como periodo.
 */
class UpcomingBillingResource extends BillingRowResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return Arr::except(parent::toArray($request), ['id', 'status', 'payment_status', 'payment', 'adjustment']);
    }
}
