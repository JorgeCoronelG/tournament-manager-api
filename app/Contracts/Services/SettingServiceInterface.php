<?php

namespace App\Contracts\Services;

interface SettingServiceInterface
{
    /**
     * Días naturales de gracia para pagar un periodo.
     */
    public function billingGraceDays(): int;

    public function billingContact(): ?string;
}
