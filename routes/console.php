<?php

use Illuminate\Foundation\Inspiring;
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

/*Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->describe('Display an inspiring quote');*/

// heimdall-gusgato: live widgets. Each source keeps its own interval, so
// running every minute only fetches what is due. The s6 svc-scheduler runs
// `artisan schedule:work` in the container.
Schedule::command('gusgato:feeds')->everyMinute()->withoutOverlapping(5);

// heimdall-gusgato: tile status dots. Up = any 2xx/3xx within 5 s.
Schedule::command('gusgato:status')->everyMinute()->withoutOverlapping(3);
