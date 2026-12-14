<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Phase 7: time-based cleanup. Correctness does not depend on it (expiry is also checked on every read and write),
// but stored statuses, history and notifications do. On the server, cron must run `php artisan schedule:run` every minute.
Schedule::command('uhc:expire-bookings')->everyMinute()->withoutOverlapping(5);

// Phase 9: rental housekeeping. Like bookings, correctness is time-based on every read and write; these keep stored
// statuses and reminders tidy.
Schedule::command('uhc:expire-clinic-reservations')->everyMinute()->withoutOverlapping(5);
Schedule::command('uhc:reconcile-clinic-allocations')->everyMinute()->withoutOverlapping(5);
Schedule::command('uhc:notify-rental-expiries')->dailyAt('03:30')->withoutOverlapping(30);

// Phase 8: notification delivery. Intents are written with each change; this turns them into notifications and queued emails.
// Plesk has proc_open disabled, so the queue worker (`queue:work --stop-when-empty`) also needs its own every-minute cron.
Schedule::command('uhc:dispatch-notifications')->everyMinute()->withoutOverlapping(5);
Schedule::command('uhc:alert-missing-meeting-links')->everyMinute()->withoutOverlapping(5);
