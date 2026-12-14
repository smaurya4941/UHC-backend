<?php

namespace App\Console\Commands;

use App\Services\Rentals\ManageAllocations;
use Illuminate\Console\Command;

/** Stores the date-aware status of tenancies (scheduled → active → ended). Reads already compute it, so a late run is harmless. */
class ReconcileClinicAllocationsCommand extends Command
{
    protected $signature = 'uhc:reconcile-clinic-allocations';

    protected $description = 'Activate tenancies that have started and end those that are over (idempotent)';

    public function handle(ManageAllocations $job): int
    {
        $r = $job->reconcile();
        $this->info(sprintf('Activated %d, ended %d allocation(s).', $r['activated'], $r['ended']));

        return self::SUCCESS;
    }
}
