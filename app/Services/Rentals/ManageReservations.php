<?php

namespace App\Services\Rentals;

use App\Enums\EnquiryStatus;
use App\Enums\ReservationStatus;
use App\Exceptions\ApiException;
use App\Models\Clinic;
use App\Models\ClinicReservation;
use App\Models\RentalEnquiry;
use App\Models\User;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Clinic holds (FR-ALL-002, 003, 006, 008; Phase 2 §6.8). A reservation is optional and short (default 48 h),
 * and holds the rental interval, not the whole 48 hours' worth of time. It blocks others only while effective:
 * stored `active` AND `expires_at` in the future. The scheduler merely tidies the stored status afterwards.
 */
class ManageReservations
{
    public function __construct(private ClinicConflicts $conflicts, private RentalEvents $events) {}

    /** @param array{clinic_id: int|string, enquiry_id: int|string, starts_on: string, ends_on: string} $in */
    public function create(User $actor, array $in): ClinicReservation
    {
        $today = ClinicConflicts::today();
        if ($in['starts_on'] < $today) {
            throw ValidationException::withMessages(['starts_on' => 'A hold must start today or later.']);
        }
        if ($in['ends_on'] <= $in['starts_on']) {
            throw ValidationException::withMessages(['ends_on' => 'The end must be after the start.']);
        }

        return ClinicLock::run((int) $in['clinic_id'], function (Clinic $clinic) use ($actor, $in) {
            $enquiry = RentalEnquiry::find($in['enquiry_id']);
            if (! $enquiry) {
                throw ValidationException::withMessages(['enquiry_id' => 'Select an enquiry.']);
            }
            if ($enquiry->status->isClosed()) {
                throw new ApiException(409, 'ENQUIRY_CLOSED', 'This enquiry is closed.');
            }
            $this->conflicts->assertFree($clinic, $in['starts_on'], $in['ends_on']);

            $r = ClinicReservation::create([
                'clinic_id' => $clinic->id, 'enquiry_id' => $enquiry->id,
                'starts_on' => $in['starts_on'], 'ends_on' => $in['ends_on'],
                'expires_at' => now()->addHours((int) Settings::get('rental.reservation_hold_hours')),
                'status' => ReservationStatus::Active, 'actor_id' => $actor->id,
            ]);
            Audit::record('reservation.created', $r, null, ['clinic_id' => $clinic->id, 'starts_on' => $r->starts_on, 'ends_on' => $r->ends_on, 'expires_at' => $r->expires_at->toIso8601String()], null, $actor->id);
            $this->events->notifyStaff('rental.reservation_created', 'reservation:'.$r->id, $actor->id);

            return $r;
        });
    }

    public function release(User $actor, ClinicReservation $reservation, string $reason): ClinicReservation
    {
        return ClinicLock::run($reservation->clinic_id, function (Clinic $clinic) use ($actor, $reservation, $reason) {
            $r = ClinicReservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            if ($r->status === ReservationStatus::Active && ! $r->isEffective()) {
                throw new ApiException(409, 'RESERVATION_EXPIRED', 'This hold has already expired.');
            }
            if ($r->status !== ReservationStatus::Active) {
                throw new ApiException(409, 'INVALID_STATUS_TRANSITION', "This reservation is already {$r->status->value}.");
            }
            $r->status = ReservationStatus::Released;
            $r->reason = $reason;
            $r->save();
            Audit::record('reservation.released', $r, ['status' => 'active'], ['status' => 'released'], $reason, $actor->id);

            return $r;
        });
    }

    /**
     * Scheduler tidy-up (`uhc:expire-clinic-reservations`): mark lapsed holds `expired`. Idempotent. A conditional
     * UPDATE per row means a hold converted a moment earlier is simply not matched.
     *
     * @return int holds marked expired this run
     */
    public function expireLapsed(): int
    {
        $count = 0;
        foreach (ClinicReservation::where('status', ReservationStatus::Active->value)->where('expires_at', '<=', now())->orderBy('id')->pluck('id') as $id) {
            DB::transaction(function () use ($id, &$count) {
                $changed = ClinicReservation::whereKey($id)->where('status', ReservationStatus::Active->value)->where('expires_at', '<=', now())
                    ->update(['status' => ReservationStatus::Expired->value, 'updated_at' => now()]);
                if ($changed) {
                    $count++;
                    $r = ClinicReservation::findOrFail($id);
                    Audit::record('reservation.expired', $r, ['status' => 'active'], ['status' => 'expired'], null, null);
                    $this->events->notifyStaff('rental.reservation_expired', 'reservation:'.$id);
                }
            });
        }

        return $count;
    }
}
