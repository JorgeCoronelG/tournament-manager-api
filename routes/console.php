<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Las tareas programadas se definen solo aquí. La hora es de México; el servidor está en UTC.
Schedule::command('billing:generate')
    ->dailyAt('03:00')
    ->timezone('America/Mexico_City')
    ->withoutOverlapping()
    ->onFailure(fn () => Log::error('billing:generate: la ejecución programada terminó con error.'));

// Después de billing:generate, para que los periodos del día ya existan. Las pasadas de las 12:00 y las 17:00 solo
// reintentan lo que falló o completan lo nuevo del día: lo ya avisado no se repite.
Schedule::command('billing:notify')
    ->cron('0 9,12,17 * * *')
    ->timezone('America/Mexico_City')
    ->withoutOverlapping()
    ->onFailure(fn () => Log::error('billing:notify: la ejecución programada terminó con error.'));

// Recordatorios push de partidos, 3 días y 1 día antes.
Schedule::command('matches:remind')
    ->dailyAt('10:00')
    ->timezone('America/Mexico_City')
    ->withoutOverlapping()
    ->onFailure(fn () => Log::error('matches:remind: la ejecución programada terminó con error.'));

// Sanciones por meses que vencieron ayer. El árbitro no depende de esto: compara la fecha del partido.
Schedule::command('sanctions:settle')
    ->dailyAt('00:10')
    ->timezone('America/Mexico_City')
    ->withoutOverlapping()
    ->onFailure(fn () => Log::error('sanctions:settle: la ejecución programada terminó con error.'));
