<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** uhc:cron: the single Plesk cron entry (HANDOFF §4 Step 5). */
class UhcCronTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_runs_every_job_in_process_and_the_daily_job_once_a_day(): void
    {
        $this->travelTo('2026-12-15 04:00:00'); // after 03:30 UTC

        $this->artisan('uhc:cron')
            ->expectsOutputToContain('uhc:expire-bookings')
            ->expectsOutputToContain('uhc:dispatch-notifications')
            ->expectsOutputToContain('uhc:notify-rental-expiries')
            ->expectsOutputToContain('queue:work')
            ->assertSuccessful();

        // Same day again: every-minute jobs run, the daily job does not.
        $this->artisan('uhc:cron --skip-queue')
            ->expectsOutputToContain('uhc:expire-bookings')
            ->doesntExpectOutputToContain('uhc:notify-rental-expiries')
            ->doesntExpectOutputToContain('queue:work')
            ->assertSuccessful();
    }

    public function test_a_tick_is_skipped_while_the_previous_one_still_runs(): void
    {
        $lock = Cache::lock('uhc:cron', 300);
        $this->assertTrue($lock->get());

        $this->artisan('uhc:cron')
            ->expectsOutputToContain('still active')
            ->doesntExpectOutputToContain('uhc:expire-bookings')
            ->assertSuccessful();

        $lock->release();
    }
}
