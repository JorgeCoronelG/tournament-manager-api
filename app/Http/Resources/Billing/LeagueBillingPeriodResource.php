<?php

namespace App\Http\Resources\Billing;

use App\Data\Billing\PeriodData;
use App\Models\Tournament;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Un periodo como lo ve la liga. Los campos se listan uno a uno: del pago solo la fecha, y del ajuste solo que lo es.
 *
 * @property array{tournament: Tournament, period: PeriodData, overdue?: bool, blocked_from?: string|null} $resource
 */
class LeagueBillingPeriodResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        ['tournament' => $tournament, 'period' => $period] = $this->resource;
        $manual = $period->adjustment !== null;

        return [
            'tournament' => ['id' => $tournament->id, 'name' => $tournament->name],
            'plan_name' => $tournament->plan_name,
            'max_teams' => $tournament->max_teams,
            'number' => $period->number,
            'starts_on' => $period->startsOn->toDateString(),
            'ends_on' => $period->endsOn->toDateString(),
            'list_price' => $period->listPrice,
            'discount' => $period->discount === null ? null : [
                'name' => $period->discount['name'],
                'percentage' => $period->discount['percentage'],
                // Un ajuste manual vale solo para su periodo: no tiene la duración del descuento del plan.
                'duration_type' => $manual ? null : $tournament->discount_duration_type,
                'duration_months' => $manual ? null : $tournament->discount_duration_months,
                'manual' => $manual,
            ],
            'discount_amount' => $period->discountAmount,
            'amount' => $period->amount,
            'payment_status' => $period->paymentStatus,
            'paid_on' => $period->payment['paid_on'] ?? null,
            // Solo los periodos guardados traen la situación de vencimiento.
            ...(array_key_exists('overdue', $this->resource)
                ? ['overdue' => $this->resource['overdue'], 'blocked_from' => $this->resource['blocked_from'] ?? null]
                : []),
        ];
    }
}
