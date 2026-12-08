<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * AI companion. Times are Bratislava wall-clock: entries get finished well
 * after midnight, so the nightly run waits until 04:00. Needs the scheduler
 * (`php artisan schedule:run` every minute — a Coolify Scheduled Task).
 */
Schedule::command('lumen:ai-day')->dailyAt('04:00')->timezone('Europe/Bratislava')->withoutOverlapping();
Schedule::command('lumen:ai-week')->weeklyOn(0, '05:00')->timezone('Europe/Bratislava')->withoutOverlapping();
