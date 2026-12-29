<?php

namespace App\Contracts\Services;

/**
 * Avisos de cobro al administrador de liga. Cada correo agrupa los torneos de una liga y de un mismo tipo.
 *
 * Los conteos son por correo: `skipped` son las ligas a las que hoy les tocaba y no se les manda (ya avisadas o sin
 * destinatario) y `details` describe cada correo enviado o, con `$dryRun`, el que se enviaría.
 *
 * @phpstan-type NoticeResult array{sent: int, skipped: int, failed: int, details: list<string>}
 */
interface BillingNotificationServiceInterface
{
    /**
     * Cobros que inician dentro de exactamente `billing_reminder_days` días.
     *
     * @return NoticeResult
     */
    public function upcoming(bool $dryRun = false): array;

    /**
     * Periodos pendientes que inician hoy.
     *
     * @return NoticeResult
     */
    public function graceStarted(bool $dryRun = false): array;

    /**
     * Torneos que quedan suspendidos hoy.
     *
     * @return NoticeResult
     */
    public function blocked(bool $dryRun = false): array;
}
