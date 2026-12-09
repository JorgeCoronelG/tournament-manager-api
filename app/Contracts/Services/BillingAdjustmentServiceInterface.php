<?php

namespace App\Contracts\Services;

use App\Exceptions\CustomErrorException;
use App\Models\BillingPeriod;
use App\Models\User;

interface BillingAdjustmentServiceInterface
{
    /**
     * Reemplaza el descuento del periodo por un porcentaje manual. Solo afecta ese periodo.
     *
     * @throws CustomErrorException Si el periodo ya está pagado.
     */
    public function adjust(BillingPeriod $period, float $percentage, string $reason, User $actor): BillingPeriod;

    /**
     * Quita el ajuste y regresa el descuento y el importe originales.
     *
     * @throws CustomErrorException Si el periodo está pagado o no tiene ajuste.
     */
    public function removeAdjustment(BillingPeriod $period): BillingPeriod;
}
