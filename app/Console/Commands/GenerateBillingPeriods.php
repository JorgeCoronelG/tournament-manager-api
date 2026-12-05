<?php

namespace App\Console\Commands;

use App\Contracts\Services\BillingPeriodSyncServiceInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class GenerateBillingPeriods extends Command
{
    protected $signature = 'billing:generate';

    protected $description = 'Crea los periodos de facturación iniciados que falten (se puede repetir sin duplicar)';

    public function handle(BillingPeriodSyncServiceInterface $billingPeriodSync): int
    {
        ['created' => $created, 'failed' => $failed] = $billingPeriodSync->syncAll();
        $message = "billing:generate: {$created} periodos nuevos, {$failed} torneos con error.";

        Log::info($message);
        $this->line($message);

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
