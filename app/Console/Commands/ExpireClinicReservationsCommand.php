<?php

namespace App\Console\Commands;

use App\Services\Rentals\ManageReservations;
use Illuminate\Console\Command;

/** Scheduled every minute. Correctness never depends on it: a lapsed hold already stops blocking at expires_at. */
class ExpireClinicReservationsCommand extends Command
{
    protected $signature = 'uhc:expire-clinic-reservations';

    protected $description = 'Mark lapsed clinic holds as expired (idempotent)';

    public function handle(ManageReservations $job): int
    {
        $this->info(sprintf('Expired %d clinic reservation(s).', $job->expireLapsed()));

        return self::SUCCESS;
    }
}
