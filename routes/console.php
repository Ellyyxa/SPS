<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('sps:send-task-due-reminders')->dailyAt('08:00')->withoutOverlapping();

// Existing delivery rows only: never creates notifications or backfills old mail.
Schedule::command('sps:retry-task-reminder-emails')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('sps:send-evening-emotion-reminders')
    ->timezone('Asia/Kuala_Lumpur')->dailyAt('20:30')->withoutOverlapping();

Schedule::command('sps:purge-student-roster-previews')->everyMinute()->withoutOverlapping();
Schedule::command('auth:clear-resets student_activation')->hourly()->withoutOverlapping();
