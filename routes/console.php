<?php

use App\Jobs\GenerateRecurringExpenses;
use App\Services\LotExpiryNotificationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('model:prune')->daily()->withoutOverlapping();
Schedule::job(new GenerateRecurringExpenses)->dailyAt('00:10')->withoutOverlapping();
Artisan::command('business:notify-expiring-lots', function (LotExpiryNotificationService $service) {
    $this->info($service->run().' lotes revisados para aviso.');
})->purpose('Notificar lotes próximos a vencer');
Schedule::command('business:notify-expiring-lots')->dailyAt('07:00')->withoutOverlapping();
