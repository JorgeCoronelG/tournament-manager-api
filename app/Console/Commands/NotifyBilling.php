<?php

namespace App\Console\Commands;

use App\Contracts\Services\BillingNotificationServiceInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class NotifyBilling extends Command
{
    protected $signature = 'billing:notify {--dry-run : Solo lista los avisos que se enviarían}';

    protected $description = 'Avisa por correo a los administradores de liga de sus cobros y suspensiones (se puede repetir sin duplicar)';

    public function handle(BillingNotificationServiceInterface $billingNotifications): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $sent = $skipped = $failed = 0;

        foreach (['upcoming', 'graceStarted', 'blocked'] as $notice) {
            // Si falla un tipo completo, los demás se envían igual.
            $result = rescue(
                fn () => $billingNotifications->{$notice}($dryRun),
                ['sent' => 0, 'skipped' => 0, 'failed' => 1, 'details' => []]
            );
            $sent += $result['sent'];
            $skipped += $result['skipped'];
            $failed += $result['failed'];

            foreach ($result['details'] as $detail) {
                $this->line($detail);
            }
        }

        if ($dryRun) {
            $this->line("billing:notify (simulación): {$sent} avisos por enviar, {$skipped} omitidos, {$failed} con error.");
        } else {
            $message = "billing:notify: {$sent} avisos enviados, {$skipped} omitidos, {$failed} con error.";
            Log::info($message);
            $this->line($message);
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
