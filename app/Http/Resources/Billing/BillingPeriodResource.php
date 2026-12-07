<?php

namespace App\Http\Resources\Billing;

use App\Data\Billing\PeriodData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property PeriodData $resource
 */
class BillingPeriodResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'number' => $this->resource->number,
            'starts_on' => $this->resource->startsOn->toDateString(),
            'ends_on' => $this->resource->endsOn->toDateString(),
            'list_price' => $this->resource->listPrice,
            'discount' => $this->resource->discount,
            'discount_amount' => $this->resource->discountAmount,
            'amount' => $this->resource->amount,
            'status' => $this->resource->status,
            'payment_status' => $this->resource->paymentStatus,
            // Pago y ajuste solo salen en los recursos del superadministrador.
            'payment' => $this->resource->payment,
            'adjustment' => $this->resource->adjustment,
        ];
    }
}
