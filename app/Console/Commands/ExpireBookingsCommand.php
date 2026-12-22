<?php

namespace App\Console\Commands;

use App\Services\Appointments\ExpireBookings;
use Illuminate\Console\Command;

/** Scheduled every minute (routes/console.php). Safe to run by hand at any time. */
class ExpireBookingsCommand extends Command
{
    protected $signature = 'uhc:expire-bookings';

    protected $description = 'Close unpaid booking holds and lapsed reschedule requests, and prune old idempotency keys';

    public function handle(ExpireBookings $job): int
    {
        $result = $job->run();
        $this->info(sprintf('Closed %d unpaid booking hold(s), expired %d reschedule request(s); pruned %d idempotency key(s).', $result['appointments'], $result['reschedules'], $result['idempotency_keys']));

        return self::SUCCESS;
    }
}
