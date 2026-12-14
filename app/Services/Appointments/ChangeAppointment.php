<?php

namespace App\Services\Appointments;

use App\Enums\AppointmentStatus;
use App\Enums\RescheduleStatus;
use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lifecycle transitions of one appointment (FRD §6.4): confirm, reject, cancel,
 * check_in (event only), start, complete and no_show.
 *
 * Every transition locks the doctor row and then the appointment row, re-reads both,
 * and asks AppointmentPolicy with that locked state. So confirm vs expire, cancel vs
 * confirm, and start vs another start are serialized and only one can win.
 */
class ChangeAppointment
{
    public function __construct(
        private AppointmentPolicy $policy,
        private DoctorAvailability $availability,
        private AppointmentEvents $events,
    ) {}

    /** @param array{reason?: string|null, readiness_confirmed?: bool} $in */
    public function run(User $actor, Appointment $appointment, string $action, array $in = []): Appointment
    {
        return DB::transaction(function () use ($actor, $appointment, $action, $in) {
            $doctor = DoctorProfile::whereKey($appointment->doctor_id)->lockForUpdate()->firstOrFail();
            $a = Appointment::with('patient')->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            $a->setRelation('doctor', $doctor);
            $now = CarbonImmutable::now();

            if ($code = $this->policy->block($actor, $a, $action, $now)) {
                throw new ApiException(AppointmentPolicy::status($code), $code, AppointmentPolicy::message($code));
            }
            $reason = isset($in['reason']) && trim((string) $in['reason']) !== '' ? trim($in['reason']) : null;
            // Doctor/staff must explain a reject, a cancel and a no-show; the patient need not.
            $staffSide = $this->policy->isAssignedDoctor($actor, $a) || $this->policy->isStaff($actor);
            if ($reason === null && (in_array($action, ['reject', 'no_show'], true) || ($action === 'cancel' && $staffSide))) {
                throw ValidationException::withMessages(['reason' => 'Give a reason.']);
            }
            $from = $a->status;

            switch ($action) {
                case 'confirm':
                    $this->availability->assertActive($doctor);
                    $a->status = AppointmentStatus::Confirmed;
                    $a->expires_at = null;
                    break;
                case 'reject':
                    $a->status = AppointmentStatus::Rejected;
                    break;
                case 'cancel':
                    $a->status = AppointmentStatus::Cancelled;
                    break;
                case 'check_in':
                    $a->checked_in_at = $now;
                    $a->checked_in_by = $actor->id;
                    break;
                case 'start':
                    if (! ($in['readiness_confirmed'] ?? false)) {
                        throw ValidationException::withMessages(['readiness_confirmed' => 'Confirm that you are ready to start.']);
                    }
                    if (! $a->checked_in_at) {
                        // Online: the doctor starting the call records attendance (D02-19).
                        $a->checked_in_at = $now;
                        $a->checked_in_by = $actor->id;
                    }
                    $a->status = AppointmentStatus::InProgress;
                    $a->started_at = $now;
                    break;
                case 'complete':
                    $a->status = AppointmentStatus::Completed;
                    $a->completed_at = $now;
                    break;
                case 'no_show':
                    $a->status = AppointmentStatus::NoShow;
                    break;
            }
            if ($a->status !== $from) {
                $a->status_reason = $reason;
            }
            $a->save();
            if ($a->status !== AppointmentStatus::Confirmed) {
                $this->closePendingReschedule($a, $actor, $now);
            }
            $this->events->record($a, match ($action) {
                'check_in' => 'checked_in',
                'start' => 'started',
                'complete' => 'completed',
                'confirm' => 'confirmed',
                'reject' => 'rejected',
                'cancel' => 'cancelled',
                'no_show' => 'no_show',
            }, $from, $actor, $reason);

            return $a;
        });
    }

    /** A request only makes sense for a confirmed appointment; close it when that ends (FRD §6.5). */
    public static function closePendingReschedule(Appointment $a, ?User $actor, CarbonImmutable $now): void
    {
        $a->rescheduleRequests()->where('status', RescheduleStatus::Pending->value)->update([
            'status' => RescheduleStatus::Withdrawn->value,
            'resolved_by' => $actor?->id,
            'resolved_at' => $now,
            'resolution_reason' => 'Appointment is no longer confirmed.',
            'updated_at' => $now,
        ]);
    }
}
