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
