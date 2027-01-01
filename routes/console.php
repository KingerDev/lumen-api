<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * AI companion. Times are Bratislava wall-clock: entries get finished well
 * after midnight, so the first run waits until 04:00, then it retries hourly
 * until yesterday's entry has synced and been analyzed (an analyzed day is a
 * no-op). Needs the scheduler (`php artisan schedule:run` every minute — a
 * Coolify Scheduled Task).
 */
Schedule::command('lumen:ai-day')->hourlyAt(0)->between('04:00', '23:00')->timezone('Europe/Bratislava')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/ai.log'));
Schedule::command('lumen:ai-week')->weeklyOn(0, '05:00')->timezone('Europe/Bratislava')->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/ai.log'));

/*
 * Yearly reviews the app has asked for. In the background, so the minutes the
 * model takes never hold up the runs above (or the scheduler task itself).
 */
Schedule::command('lumen:ai-year')->everyMinute()->withoutOverlapping(30)->runInBackground()
    ->appendOutputTo(storage_path('logs/ai.log'));
