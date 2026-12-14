<?php

namespace App\Console\Commands;

use App\Services\Rentals\ManageAllocations;
use Illuminate\Console\Command;

/** Daily reminders for tenancies ending in 30 / 7 days and holds ending soon. Deduplicated per event and record. */
class NotifyRentalExpiriesCommand extends Command
{
    protected $signature = 'uhc:notify-rental-expiries';

    protected $description = 'Queue staff reminders for tenancies and holds that end soon (idempotent)';

    public function handle(ManageAllocations $job): int
    {
        $this->info(sprintf('Queued %d reminder(s).', $job->remind()));

        return self::SUCCESS;
    }
}
