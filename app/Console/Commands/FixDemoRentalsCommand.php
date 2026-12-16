<?php

namespace App\Console\Commands;

use App\Console\Concerns\WritesReport;
use App\Enums\AllocationStatus;
use App\Enums\Role;
use App\Exceptions\ApiException;
use App\Models\Clinic;
use App\Models\ClinicAllocation;
use App\Models\ClinicBlock;
use App\Models\ClinicReservation;
use App\Models\DoctorProfile;
use App\Models\User;
use App\Services\Rentals\ClinicConflicts;
use App\Services\Rentals\ManageAllocations;
use App\Services\Rentals\ManageBlocks;
use App\Services\Rentals\ManageReservations;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * One-off clean-up for databases seeded before 15 Dec 2026, where demo tenancies, holds and maintenance blocks
 * sat on the clinics that are the demo doctors' own consultation rooms and hid their in-clinic slots.
 *
 *   php artisan uhc:fix-demo-rentals            # dry run: only prints what it would do
 *   php artisan uhc:fix-demo-rentals --apply    # does it
 *
 * Safe on a live database: it only looks at clinics linked to a doctor's room, and only touches records that are
 * clearly demo data (tenant or enquiry email on example.com, UHC-DEMO agreement numbers, the seeder's block reasons).
 * Anything else that blocks a doctor's room is listed and left alone. It uses the normal services, so every change
 * is audited and nothing is deleted. Safe to run twice.
 */
class FixDemoRentalsCommand extends Command
{
    use WritesReport;

    protected $signature = 'uhc:fix-demo-rentals {--apply : Make the changes (without it nothing is written)} {--actor=admin@uhc.example.com : Admin account recorded as the actor in the audit log} {--stderr : Print the report to the error stream (for panels that hide normal output)}';

    protected $description = 'Free the demo doctors\' consultation rooms from demo tenancies, holds and maintenance blocks (one-off)';

    private const DEMO_BLOCK_REASONS = ['AC servicing', 'Interior renovation', 'Maintenance'];

    public function handle(ManageAllocations $allocations, ManageReservations $reservations, ManageBlocks $blocks): int
    {
        $apply = (bool) $this->option('apply');
        $actor = User::where('email', $this->option('actor'))->first();
        if (! $actor || ! $actor->hasRole(Role::Admin)) {
            $this->say('The --actor must be an existing admin account.', 'error');

            return self::FAILURE;
        }

        $roomIds = DoctorProfile::whereNotNull('consultation_room_id')->pluck('consultation_room_id')->unique();
        $clinicIds = Clinic::whereIn('consultation_room_id', $roomIds)->pluck('id');
        $today = ClinicConflicts::today();
        $this->say(($apply ? 'APPLYING' : 'DRY RUN (add --apply to make changes)').": {$clinicIds->count()} clinic(s) are doctors' consultation rooms.");
        $done = $left = 0;
        $reason = 'Demo data moved off a doctor consultation room (uhc:fix-demo-rentals)';

        // Tenancies that have not started are cancelled; running ones end today (the original dates stay on record).
        $live = ClinicAllocation::with(['tenant', 'clinic'])->whereIn('clinic_id', $clinicIds)->whereIn('status', [AllocationStatus::Scheduled->value, AllocationStatus::Active->value])
            ->whereRaw('COALESCE(effective_end, ends_on) > ?', [$today])->orderBy('id')->get();
        foreach ($live as $a) {
            $label = "tenancy #{$a->id} on clinic {$a->clinic->room_number} ({$a->tenant->name}, {$a->starts_on} to {$a->ends_on})";
            if (! $this->isDemoTenancy($a)) {
                $this->say("LEFT ALONE  {$label}: not demo data. End it in Admin > Tenancies if it should not block the room.");
                $left++;

                continue;
            }
            $started = $a->effectiveStatus() === AllocationStatus::Active;
            $this->say(($started ? 'END TODAY    ' : 'CANCEL       ').$label);
            if ($apply) {
                $this->attempt(function () use ($a, $started, $actor, $allocations, $today, $reason) {
                    if (! $started) {
                        $allocations->cancel($actor, $a, $reason);

                        return;
                    }
                    // The handover day must fall after the start and before the agreed end.
                    $end = max($today, CarbonImmutable::parse($a->starts_on)->addDay()->toDateString());
                    $allocations->terminate($actor, $a, $end, $reason);
                }, $done, $left);
            } else {
                $done++;
            }
        }

        foreach (ClinicReservation::with(['enquiry', 'clinic'])->whereIn('clinic_id', $clinicIds)->effective()->orderBy('id')->get() as $r) {
            $label = "hold #{$r->id} on clinic {$r->clinic->room_number} ({$r->enquiry?->name}, until {$r->expires_at})";
            if (! str_ends_with(strtolower((string) $r->enquiry?->email), '@example.com')) {
                $this->say("LEFT ALONE  {$label}: not demo data. Release it in Admin > Clinic holds if needed.");
                $left++;

                continue;
            }
            $this->say('RELEASE      '.$label);
            $apply ? $this->attempt(fn () => $reservations->release($actor, $r, $reason), $done, $left) : $done++;
        }

        foreach (ClinicBlock::with('clinic')->whereIn('clinic_id', $clinicIds)->unreleased()->where('ends_on', '>', $today)->orderBy('id')->get() as $b) {
            $label = "maintenance block #{$b->id} on clinic {$b->clinic->room_number} ({$b->reason}, {$b->starts_on} to {$b->ends_on})";
            if (! in_array($b->reason, self::DEMO_BLOCK_REASONS, true)) {
                $this->say("LEFT ALONE  {$label}: not a demo block.");
                $left++;

                continue;
            }
            $this->say('RELEASE      '.$label);
            $apply ? $this->attempt(fn () => $blocks->release($actor, $b, $reason), $done, $left) : $done++;
        }

        // A clinic set to maintenance or inactive also hides its doctor's slots. That is a deliberate staff decision, so report only.
        foreach (Clinic::whereIn('id', $clinicIds)->where('operational_status', '!=', 'active')->get() as $c) {
            $this->say("LEFT ALONE  clinic {$c->room_number} is set to {$c->operational_status->value}. Set it to Active in Admin > Rental clinics if its doctor should take in-clinic visits.");
            $left++;
        }

        $this->say(($apply ? "Changed {$done}" : "Would change {$done}").", left alone {$left}.", 'info');

        return self::SUCCESS;
    }

    private function isDemoTenancy(ClinicAllocation $a): bool
    {
        return str_ends_with(strtolower((string) $a->tenant?->email), '@example.com') || str_starts_with((string) $a->agreement_reference, 'UHC-DEMO-');
    }

    /** One bad record must not stop the rest; it is counted as left alone with the reason shown. */
    private function attempt(callable $change, int &$done, int &$left): void
    {
        try {
            $change();
            $done++;
        } catch (ApiException|ValidationException $e) {
            $this->say('  FAILED: '.($e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage()));
            $left++;
        }
    }
}
