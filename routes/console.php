<?php

use App\Console\Commands\UhcCronCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Time-based jobs. The list lives in UhcCronCommand so both ways of running them stay identical:
|  - Hosts that allow child processes (local, normal VPS): cron runs `php artisan schedule:run` every minute,
|    plus a queue worker (`php artisan queue:work`).
|  - Plesk (proc_open disabled, so schedule:run cannot start commands): cron runs `php artisan uhc:cron`
|    every minute, which runs the same jobs and drains the queue in-process. See docs/reference/deployment-cron.md.
|
| Phase 7  uhc:expire-bookings              pending bookings / reschedule requests → expired; prune idempotency keys
| Phase 9  uhc:expire-clinic-reservations   lapsed clinic holds
| Phase 9  uhc:reconcile-clinic-allocations tenancy start/end statuses
| Phase 8  uhc:dispatch-notifications       notification intents → in-app notifications + queued emails
| Phase 8  uhc:alert-missing-meeting-links  online visit starting soon without a video link
| Phase 9  uhc:notify-rental-expiries       daily tenancy-expiry reminders
| The Phase 9 hold/tenancy jobs are scheduled only when UHC_RENTALS_FULL=true (simplified rental process).
| Correctness never depends on these: expiry is also checked on every read and write.
*/
foreach (UhcCronCommand::everyMinute() as $command) {
    Schedule::command($command)->everyMinute()->withoutOverlapping(5);
}
foreach (UhcCronCommand::daily() as $command => $at) {
    Schedule::command($command)->dailyAt($at)->withoutOverlapping(30);
}
