<?php

use App\Jobs\GenerateRecurringExpenses;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('model:prune')->daily()->withoutOverlapping();
Schedule::job(new GenerateRecurringExpenses)->dailyAt('00:10')->withoutOverlapping();
