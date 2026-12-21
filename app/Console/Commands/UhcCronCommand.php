<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One cron entry for hosts where `schedule:run` cannot work (HANDOFF §4 Step 5).
 *
 * Laravel's scheduler starts every scheduled command as a child process (Symfony Process → proc_open),
 * and Plesk's CLI PHP has proc_open disabled. This command runs the same jobs IN THIS PROCESS with
 * Artisan::call(), then drains the database queue, so the server needs a single every-minute cron:
 *
 *     php artisan uhc:cron
 *
 * The job list below is also what routes/console.php schedules, so local `schedule:run` and this command never drift.
 * Each job is safe to run by hand and correctness never depends on it (expiry is checked on every read and write).
 */
class UhcCronCommand extends Command
{
    /** Jobs that run on every tick. */
    public const EVERY_MINUTE = [
        'uhc:expire-bookings',
        'uhc:dispatch-notifications',
        'uhc:alert-missing-meeting-links',
    ];

    /** Jobs that run once a day, at or after this time (app time zone, UTC). */
    public const DAILY = [
        'uhc:purge-old-data' => '04:00',
    ];

    /** Hold/tenancy jobs. Only scheduled when the full rental workflow is on (UHC_RENTALS_FULL); commands stay in the code. */
    public const RENTAL_EVERY_MINUTE = ['uhc:expire-clinic-reservations', 'uhc:reconcile-clinic-allocations'];

    public const RENTAL_DAILY = ['uhc:notify-rental-expiries' => '03:30'];

    /** @return list<string> */
    public static function everyMinute(): array
    {
        return config('uhc.rentals_full') ? [...self::EVERY_MINUTE, ...self::RENTAL_EVERY_MINUTE] : self::EVERY_MINUTE;
    }

    /** @return array<string, string> */
    public static function daily(): array
    {
        return config('uhc.rentals_full') ? [...self::DAILY, ...self::RENTAL_DAILY] : self::DAILY;
    }

    protected $signature = 'uhc:cron
        {--skip-queue : Do not process queued jobs (use when a real queue worker is running)}
        {--queue-seconds=40 : Longest time to spend on queued jobs in one tick}';

    protected $description = 'Run all UHC scheduled jobs and the queue in-process (cron entry for hosts without proc_open)';

    public function handle(): int
    {
        // One tick at a time: a slow tick must not overlap the next minute's run.
        $lock = Cache::lock('uhc:cron', 300);
        if (! $lock->get()) {
            $this->warn('Another uhc:cron run is still active; skipping this tick.');

            return self::SUCCESS;
        }

        $failed = 0;
        try {
            foreach (self::everyMinute() as $command) {
                $failed += $this->runJob($command) ? 0 : 1;
            }

            $now = now();
            foreach (self::daily() as $command => $at) {
                // Cache::add succeeds once per day, so the daily job runs on the first tick at or after its time.
                if ($now->format('H:i') >= $at && Cache::add('uhc:cron:daily:'.$command.':'.$now->toDateString(), true, now()->addDays(2))) {
                    $failed += $this->runJob($command) ? 0 : 1;
                }
            }

            if (! $this->option('skip-queue')) {
                // Emails queued by uhc:dispatch-notifications (and any other job). Retries and back-off come from each job class.
                $failed += $this->runJob('queue:work', [
                    '--stop-when-empty' => true,
                    '--max-time' => max(1, (int) $this->option('queue-seconds')),
                ]) ? 0 : 1;
            }
        } finally {
            $lock->release();
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** Runs one Artisan command in this process; a failure is reported and the other jobs still run. */
    private function runJob(string $command, array $arguments = []): bool
    {
        try {
            $code = Artisan::call($command, $arguments);
            $this->line(trim($command.': '.trim(Artisan::output())));

            return $code === self::SUCCESS;
        } catch (Throwable $e) {
            report($e);
            $this->error($command.' failed: '.$e->getMessage());

            return false;
        }
    }
}
