<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Sprint 8 — close-date-approaching reminders for evaluation forms.
Schedule::command('evaluation:notify-close-date')->dailyAt('07:00');

// Sprint 8 — class-visit reminder (tomorrow's visits).
Schedule::command('evaluation:notify-visit-reminder')->dailyAt('07:30');

// Card #233 — school-calendar pre-event reminders.
Schedule::command('school-calendar:send-reminders')->everyFiveMinutes();

// إدارة رسائل غياب الطالب — auto mode, fires per-school once local time
// passes its configured end-of-day send_time.
Schedule::command('attendance:send-daily-absence-messages')->hourly();

// البرامج التعليمية الخاصة (#368) — finalize attempts whose server deadline has passed.
Schedule::command('special-programs:finalize-overdue')->everyFiveMinutes();
Schedule::command('exams:finish-overdue')->everyMinute();

if (config('awwal_plus.sync')) {
    Schedule::command('awwal-plus:sync --trigger=schedule')->everyFiveMinutes()->withoutOverlapping();
    Schedule::command('awwal-plus:health')->everyFifteenMinutes()->withoutOverlapping();
}

// Rawani hub — only when the module is enabled on this instance.
if (config('rawani_hub.enabled')) {
    Schedule::command('hub:sync-pending')->everyFiveMinutes()->withoutOverlapping();
    Schedule::command('hub:expire')->hourly()->withoutOverlapping();
    Schedule::command('hub:reconcile-payments')->everyTenMinutes()->withoutOverlapping();
    // Directory mirror: a nightly walk, and once a week a full walk that also marks unseen rows missing.
    Schedule::command('hub:mirror')->dailyAt('02:30')->days([0, 1, 2, 3, 4, 6])->withoutOverlapping();
    Schedule::command('hub:mirror --full')->fridays()->at('02:30')->withoutOverlapping();
}
