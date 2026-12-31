<?php

namespace App\Console\Commands;

use App\Contracts\Services\MatchReminderServiceInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RemindMatches extends Command
{
    protected $signature = 'matches:remind';

    protected $description = 'Recuerda por push los partidos de dentro de 3 días y de mañana (se puede repetir sin duplicar)';

    public function handle(MatchReminderServiceInterface $reminders): int
    {
        $message = "matches:remind: {$reminders->send()} recordatorios enviados.";
        Log::info($message);
        $this->line($message);

        return self::SUCCESS;
    }
}
