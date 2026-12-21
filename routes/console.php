<?php

use App\Support\AgentLoop\ScheduledFeeds;
use Illuminate\Support\Facades\Schedule;

foreach (ScheduledFeeds::all() as $feed) {
    $event = Schedule::command('feeds:scheduled', [$feed['command']])
        ->cron($feed['cron'])
        ->timezone(ScheduledFeeds::TIMEZONE)
        ->appendOutputTo('/proc/1/fd/1')
        ->withoutOverlapping();

    if ($feed['background'] ?? false) {
        $event->runInBackground();
    }

    if (isset($feed['external_command'])) {
        $event->when(fn () => !filter_var(env('GOSSLUZHBA_EXTERNAL_RUNNER', false), FILTER_VALIDATE_BOOLEAN));
    }
}

// Avito
Schedule::command('avito:feed')
    ->lastDayOfMonth('07:00')
    ->timezone('Europe/Moscow')
    ->appendOutputTo('/proc/1/fd/1')
    ->withoutOverlapping();

Schedule::command('avito:refresh')
    ->cron('0 3 1 * *')
    ->timezone('Europe/Moscow')
    ->appendOutputTo('/proc/1/fd/1')
    ->withoutOverlapping();

// Ключ мобильного API живёт до обновления приложения: проверяем ежедневно.
Schedule::command('avito:client-key refresh')
    ->dailyAt('04:10')
    ->timezone('Europe/Moscow')
    ->appendOutputTo('/proc/1/fd/1')
    ->withoutOverlapping(180);
