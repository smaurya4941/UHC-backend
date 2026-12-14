<?php

namespace App\Services\Rentals;

use App\Enums\AllocationStatus;
use App\Enums\EnquiryStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicAllocation;
use App\Models\ClinicReservation;
use App\Models\DoctorProfile;
use App\Models\RentalEnquiry;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tenancies, agreed offline (FR-ALL-004…015; Phase 2 §6.11). The system records the agreement; it does not draft,
 * sign or collect money. Every write takes the clinic lock and re-checks ALL blocking commitments (reservations,
 * other tenancies, maintenance and consultations) for the full resulting interval.
 *
 * Intervals are [starts_on, ends_on). Early termination sets `effective_end` and keeps the original dates.
 * Commercial terms are snapshots on the row; each change is audited with before and after values.
 */
class ManageAllocations
{
    public function __construct(private ClinicConflicts $conflicts, private RentalEvents $events) {}

    /**
     * Direct allocation, or atomic conversion of a hold when `reservation_id` is given.
     *
     * @param  array<string, mixed>  $in  validated CreateAllocationRequest data
     */
    public function create(User $actor, array $in): ClinicAllocation
    {
        $today = ClinicConflicts::today();
        $this->assertTerm($in['starts_on'], $in['ends_on']);
        // Recording a tenancy that has already started is a go-live migration, so it needs a reason (D02-28).
        if ($in['starts_on'] < $today && blank($in['reason'] ?? null)) {
            throw ValidationException::withMessages(['reason' => 'Give a reason for recording a tenancy that has already started.']);
        }
        if (! ($in['agreement_confirmed'] ?? false)) {
            throw new ApiException(409, 'AGREEMENT_NOT_CONFIRMED', 'Confirm that the agreement was signed offline.');
        }

        return ClinicLock::run((int) $in['clinic_id'], function (Clinic $clinic) use ($actor, $in, $today) {
            $tenant = Tenant::whereKey($in['tenant_id'])->lockForUpdate()->first();
            if (! $tenant) {
                throw ValidationException::withMessages(['tenant_id' => 'Select a tenant.']);
            }
            if (! $tenant->isVerified()) {
                throw new ApiException(409, 'TENANT_NOT_VERIFIED', 'Verify the tenant before allocating a clinic.');
            }

            $reservation = null;
            if (! empty($in['reservation_id'])) {
                $reservation = ClinicReservation::whereKey($in['reservation_id'])->lockForUpdate()->first();
                if (! $reservation) {
                    throw ValidationException::withMessages(['reservation_id' => 'Select a reservation.']);
                }
                if ($reservation->status === ReservationStatus::Active && ! $reservation->isEffective()) {
                    throw new ApiException(409, 'RESERVATION_EXPIRED', 'This hold has expired. Create a new hold or allocate directly.');
                }
                if ($reservation->status !== ReservationStatus::Active) {
                    throw new ApiException(409, 'INVALID_STATUS_TRANSITION', "This reservation is already {$reservation->status->value}.");
                }
                // Conversion must match what was held: a different clinic or period is a new commitment, not a conversion.
                if ($reservation->clinic_id !== $clinic->id || $reservation->starts_on !== $in['starts_on'] || $reservation->ends_on !== $in['ends_on']
                    || (! empty($in['enquiry_id']) && (int) $in['enquiry_id'] !== $reservation->enquiry_id)) {
                    throw ValidationException::withMessages(['reservation_id' => 'The clinic, enquiry and dates must match the reservation.']);
                }
            }
            $enquiryId = $reservation?->enquiry_id ?? ($in['enquiry_id'] ?? null);
            if ($enquiryId) {
                $enquiry = RentalEnquiry::find($enquiryId);
                if (! $enquiry) {
                    throw ValidationException::withMessages(['enquiry_id' => 'Select an enquiry.']);
                }
                if ($enquiry->status !== EnquiryStatus::Accepted) {
                    throw new ApiException(409, 'ENQUIRY_NOT_ACCEPTED', 'Accept the enquiry before allocating a clinic for it.');
                }
            }

            // Only the hold being converted is excluded; every other commitment still counts.
            $this->conflicts->assertFree($clinic, $in['starts_on'], $in['ends_on'], $tenant, ignoreReservation: $reservation?->id);

            $a = ClinicAllocation::create([
                'clinic_id' => $clinic->id, 'tenant_id' => $tenant->id, 'enquiry_id' => $enquiryId, 'reservation_id' => $reservation?->id,
                'starts_on' => $in['starts_on'], 'ends_on' => $in['ends_on'],
                'rent_minor' => $in['rent_minor'], 'deposit_minor' => $in['deposit_minor'], 'inclusions' => $in['inclusions'],
                'agreement_reference' => $in['agreement_reference'], 'agreement_confirmed_at' => $in['agreement_confirmed_at'] ?? now(),
                'verified_by' => $tenant->verified_by, 'actor_id' => $actor->id,
                'status' => $in['starts_on'] <= $today ? AllocationStatus::Active : AllocationStatus::Scheduled,
                'reason' => $in['reason'] ?? null,
            ]);
            if ($reservation) {
                $reservation->status = ReservationStatus::Converted;
                $reservation->save();
            }
            Audit::record('allocation.created', $a, null, $this->terms($a) + ['status' => $a->status->value, 'reservation_id' => $reservation?->id], $in['reason'] ?? null, $actor->id);
            $this->events->notifyStaff('rental.allocation_created', 'allocation:'.$a->id, $actor->id);

            return $a;
        });
    }

    /**
     * Change the agreed end date, rent, deposit or inclusions. The whole new interval is re-checked. The previous
     * terms are kept in the audit entry (restricted to audit viewers), never overwritten silently.
     *
     * @param  array{ends_on?: string, rent_minor?: int, deposit_minor?: int, inclusions?: string, reason: string}  $in
     */
    public function amend(User $actor, ClinicAllocation $allocation, array $in): ClinicAllocation
    {
        return ClinicLock::run($allocation->clinic_id, function (Clinic $clinic) use ($actor, $allocation, $in) {
            $a = $this->lockLive($allocation);
            $today = ClinicConflicts::today();
            $before = $this->terms($a);
            $newEnd = $in['ends_on'] ?? $a->ends_on;
            if ($newEnd !== $a->ends_on) {
                $this->assertTerm($a->starts_on, $newEnd);
                if ($newEnd <= $today) {
                    throw ValidationException::withMessages(['ends_on' => 'The new end date must be in the future. To end the tenancy now, terminate it.']);
                }
                $tenant = Tenant::findOrFail($a->tenant_id);
                $this->conflicts->assertFree($clinic, $a->starts_on, max($newEnd, $a->ends_on), $tenant, ignoreAllocation: $a->id);
            }
            foreach (['ends_on', 'rent_minor', 'deposit_minor', 'inclusions'] as $field) {
                if (array_key_exists($field, $in)) {
                    $a->{$field} = $in[$field];
                }
            }
            if (! $a->isDirty()) {
                throw ValidationException::withMessages(['ends_on' => 'Nothing was changed.']);
            }
            $a->save();
            Audit::record('allocation.amended', $a, $before, $this->terms($a), $in['reason'], $actor->id);

            return $a;
        });
    }

    /** Before the start date only. After it, the tenancy is ended with terminate(). */
    public function cancel(User $actor, ClinicAllocation $allocation, string $reason): ClinicAllocation
    {
        return ClinicLock::run($allocation->clinic_id, function (Clinic $clinic) use ($actor, $allocation, $reason) {
            $a = $this->lockLive($allocation);
            if ($a->effectiveStatus() !== AllocationStatus::Scheduled) {
                throw new ApiException(409, 'INVALID_STATUS_TRANSITION', 'Only a tenancy that has not started can be cancelled. Terminate an active tenancy instead.');
            }
            $a->status = AllocationStatus::Cancelled;
            $a->reason = $reason;
            $a->save();
            Audit::record('allocation.cancelled', $a, ['status' => 'scheduled'], ['status' => 'cancelled'], $reason, $actor->id);

            return $a;
        });
    }

    /**
     * Early end. `effective_end` is the first day the clinic is free again; today means "free from today".
     * The original end date is kept. Nothing is cancelled: consultations that depended on the tenancy are
     * counted for staff to review (the tenant's own doctor's bookings in this room after the handover).
     *
     * @return array{allocation: ClinicAllocation, appointments_to_review: int}
     */
    public function terminate(User $actor, ClinicAllocation $allocation, string $effectiveEnd, string $reason): array
    {
        return ClinicLock::run($allocation->clinic_id, function (Clinic $clinic) use ($actor, $allocation, $effectiveEnd, $reason) {
            $a = $this->lockLive($allocation);
            $today = ClinicConflicts::today();
            if ($a->effectiveStatus() !== AllocationStatus::Active) {
                throw new ApiException(409, 'INVALID_STATUS_TRANSITION', 'Only an active tenancy can be terminated. Cancel one that has not started.');
            }
            if ($effectiveEnd < $today || $effectiveEnd <= $a->starts_on || $effectiveEnd >= $a->ends_on) {
                throw ValidationException::withMessages(['effective_end' => 'Choose a handover date from today up to, but before, the agreed end date.']);
            }
            $before = ['status' => $a->status->value, 'effective_end' => $a->effective_end];
            $a->status = AllocationStatus::Terminated;
            $a->effective_end = $effectiveEnd;
            $a->reason = $reason;
            $a->save();
            Audit::record('allocation.terminated', $a, $before, ['status' => 'terminated', 'effective_end' => $effectiveEnd, 'ends_on' => $a->ends_on], $reason, $actor->id);
            $this->events->notifyStaff('rental.allocation_terminated', 'allocation:'.$a->id, $actor->id);

            return ['allocation' => $a, 'appointments_to_review' => $this->dependentAppointments($clinic, $a, $effectiveEnd)];
        });
    }

    /**
     * Scheduler tidy-up (`uhc:reconcile-clinic-allocations`): store the date-aware status. Reads never depend on it
     * (ClinicAllocation::effectiveStatus). Idempotent.
     *
     * @return array{activated: int, ended: int}
     */
    public function reconcile(): array
    {
        $today = ClinicConflicts::today();
        $activated = $ended = 0;
        $live = ClinicAllocation::whereIn('status', [AllocationStatus::Scheduled->value, AllocationStatus::Active->value])->orderBy('id')->get();
        foreach ($live as $row) {
            $target = $row->effectiveStatus($today);
            if ($target === $row->status) {
                continue;
            }
            DB::transaction(function () use ($row, $target, &$activated, &$ended) {
                $changed = ClinicAllocation::whereKey($row->id)->where('status', $row->status->value)->update(['status' => $target->value, 'updated_at' => now()]);
                if ($changed) {
                    $target === AllocationStatus::Active ? $activated++ : $ended++;
                    Audit::record('allocation.'.($target === AllocationStatus::Active ? 'activated' : 'ended'), $row, ['status' => $row->status->value], ['status' => $target->value], null, null);
                }
            });
        }

        return ['activated' => $activated, 'ended' => $ended];
    }

    /**
     * Reminders `uhc:notify-rental-expiries`: tenancies ending in N days (settings) and holds ending within 12 h.
     * One intent per event and subject, so running it again sends nothing new.
     */
    public function remind(): int
    {
        $before = DB::table('notification_intents')->count();
        $today = CarbonImmutable::parse(ClinicConflicts::today());
        foreach ((array) Settings::get('rental.expiry_reminder_days') as $days) {
            $end = $today->addDays((int) $days)->toDateString();
            ClinicAllocation::occupying()->whereIn('status', [AllocationStatus::Scheduled->value, AllocationStatus::Active->value])
                ->whereRaw('COALESCE(effective_end, ends_on) = ?', [$end])->pluck('id')
                ->each(fn ($id) => $this->events->notifyStaff("rental.expiring_{$days}d", 'allocation:'.$id));
        }
        ClinicReservation::effective()->where('expires_at', '<=', now()->addHours(12))->pluck('id')
            ->each(fn ($id) => $this->events->notifyStaff('rental.reservation_expiring', 'reservation:'.$id));

        return DB::table('notification_intents')->count() - $before;
    }

    // ------------------------------------------------------------------ internals

    private function lockLive(ClinicAllocation $allocation): ClinicAllocation
    {
        $a = ClinicAllocation::whereKey($allocation->id)->lockForUpdate()->firstOrFail();
        if (! in_array($a->status, [AllocationStatus::Scheduled, AllocationStatus::Active], true) || $a->effectiveStatus() === AllocationStatus::Ended) {
            throw new ApiException(409, 'INVALID_STATUS_TRANSITION', "A {$a->effectiveStatus()->value} tenancy can no longer be changed.");
        }

        return $a;
    }

    /** End after start, and at least `rental.min_term_months` long (FR-ALL-015). */
    private function assertTerm(string $start, string $end): void
    {
        if ($end <= $start) {
            throw ValidationException::withMessages(['ends_on' => 'The end must be after the start.']);
        }
        $months = (int) Settings::get('rental.min_term_months');
        if (CarbonImmutable::parse($start)->addMonths($months)->toDateString() > $end) {
            throw ValidationException::withMessages(['ends_on' => "A tenancy must be at least $months month(s) long."]);
        }
    }

    /** @return array<string, mixed> */
    private function terms(ClinicAllocation $a): array
    {
        return ['clinic_id' => $a->clinic_id, 'tenant_id' => $a->tenant_id, 'starts_on' => $a->starts_on, 'ends_on' => $a->ends_on,
            'rent_minor' => $a->rent_minor, 'deposit_minor' => $a->deposit_minor, 'inclusions' => $a->inclusions, 'agreement_reference' => $a->agreement_reference];
    }

    private function dependentAppointments(Clinic $clinic, ClinicAllocation $a, string $from): int
    {
        $tenant = Tenant::find($a->tenant_id);
        if (! $clinic->consultation_room_id || ! $tenant?->user_id) {
            return 0;
        }

        return Appointment::holding()->where('mode', 'in_clinic')->where('consultation_room_id', $clinic->consultation_room_id)
            ->where('starts_at', '>=', $this->conflicts->toUtc($from))
            ->whereIn('doctor_id', DoctorProfile::where('user_id', $tenant->user_id)->select('id'))->count();
    }
}
