<?php

namespace App\Console\Commands;

use App\Contracts\Services\SanctionProgressServiceInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SettleSanctions extends Command
{
    protected $signature = 'sanctions:settle';

    protected $description = 'Cierra las sanciones por meses que ya vencieron y arranca la siguiente (se puede repetir)';

    public function handle(SanctionProgressServiceInterface $sanctions): int
    {
        $message = "sanctions:settle: {$sanctions->settleDue()} jugadores actualizados.";
        Log::info($message);
        $this->line($message);

        return self::SUCCESS;
    }
}
