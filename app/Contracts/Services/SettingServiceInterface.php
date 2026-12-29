<?php

namespace App\Contracts\Services;

use App\Core\Enum\BillingNotificationType;

interface SettingServiceInterface
{
    /**
     * Días naturales de gracia para pagar un periodo.
     */
    public function billingGraceDays(): int;

    public function billingContact(): ?string;

    /**
     * Días antes del inicio de un periodo en que se avisa del próximo cobro.
     */
    public function billingReminderDays(): int;

    /**
     * Avisos de cobro encendidos; todos si no hay ajuste guardado y ninguno con una lista vacía.
     *
     * @return list<BillingNotificationType>
     */
    public function billingNotificationTypes(): array;
}
