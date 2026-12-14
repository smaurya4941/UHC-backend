<?php

namespace App\Services\Appointments;

use App\Enums\ConsultationMode;
use App\Enums\RescheduleStatus;
use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\ConsultationRoom;
use App\Models\DoctorProfile;
use App\Models\PatientProfile;
use App\Models\RescheduleRequest;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Services\Doctors\GenerateSlots;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reschedule by request and approval (FRD §6.5, D02-05).
 *
 * - The target must be a valid slot when requested, but it is NOT held.
 * - Same doctor, mode, fee and duration; only start/end move (RULE-APT-04).
 * - Approval locks doctor → room → patient → appointment → request, re-validates the
 *   target while ignoring the appointment itself, then swaps the times atomically.
 *   If the target is gone, nothing changes and the original stays confirmed.
 */
class ManageReschedules
{
    public function __construct(
        private AppointmentPolicy $policy,
        private GenerateSlots $slots,
        private DoctorAvailability $availability,
        private AppointmentEvents $events,
    ) {}

    /** @param array{target_starts_at: string, reason?: string|null} $in */
    public function request(User $actor, Appointment $appointment, array $in): RescheduleRequest
    {
        $target = CarbonImmutable::parse($in['target_starts_at'])->utc();

        try {
            return DB::transaction(function () use ($actor, $appointment, $in, $target) {
                $doctor = DoctorProfile::whereKey($appointment->doctor_id)->lockForUpdate()->firstOrFail();
                $a = Appointment::with('patient')->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
                $a->setRelation('doctor', $doctor);
                $now = CarbonImmutable::now();
                $this->expireStale($a, $now);

                if ($code = $this->policy->block($actor, $a, 'reschedule', $now)) {
                    throw new ApiException(AppointmentPolicy::status($code), $code, AppointmentPolicy::message($code));
                }
                if ($target->equalTo($a->starts_at)) {
                    throw ValidationException::withMessages(['target_starts_at' => 'Choose a different time.']);
                }
                $slot = $this->assertTargetFree($doctor, $a, $target);

                $request = $a->rescheduleRequests()->create([
                    'requested_by' => $actor->id,
                    'target_starts_at' => $slot['start']->utc(),
                    'target_ends_at' => $slot['end']->utc(),
                    'status' => RescheduleStatus::Pending,
                    // Approval must happen before both the original and the target start.
                    'expires_at' => $a->starts_at->min($slot['start']->utc()),
                    'reason' => $in['reason'] ?? null,
                ]);
                $this->events->record($a, 'reschedule_requested', $a->status, $actor, $in['reason'] ?? null, null, [$slot['start']->utc(), $slot['end']->utc()]);

                return $request->setRelation('appointment', $a);
            });
        } catch (UniqueConstraintViolationException) {
            // pending_marker unique index (P4-23): the database's own guard against a second pending request.
            throw new ApiException(409, 'RESCHEDULE_PENDING', AppointmentPolicy::message('RESCHEDULE_PENDING'));
        }
    }

    /** @param array{reason?: string|null} $in */
    public function resolve(User $actor, RescheduleRequest $request, string $action, array $in = []): RescheduleRequest
    {
        $a0 = $request->appointment;

        return DB::transaction(function () use ($actor, $request, $action, $in, $a0) {
            $doctor = DoctorProfile::whereKey($a0->doctor_id)->lockForUpdate()->firstOrFail();
            if ($action === 'approve') {
                if ($a0->mode === ConsultationMode::InClinic->value && $doctor->consultation_room_id) {
                    ConsultationRoom::whereKey($doctor->consultation_room_id)->lockForUpdate()->first();
                    \App\Services\Rentals\ClinicLock::lockLinked($doctor->consultation_room_id);
                }
                PatientProfile::whereKey($a0->patient_id)->lockForUpdate()->firstOrFail();
            }
            $a = Appointment::with('patient')->whereKey($a0->id)->lockForUpdate()->firstOrFail();
            $a->setRelation('doctor', $doctor);
            $r = RescheduleRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $r->setRelation('appointment', $a);
            $now = CarbonImmutable::now();

            if ($code = $this->policy->requestBlock($actor, $r, $action, $now)) {
                throw new ApiException(AppointmentPolicy::status($code), $code, AppointmentPolicy::message($code));
            }
            $reason = isset($in['reason']) && trim((string) $in['reason']) !== '' ? trim($in['reason']) : null;
            if ($action === 'reject' && $reason === null) {
                throw ValidationException::withMessages(['reason' => 'Give a reason.']);
            }

            if ($action === 'approve') {
                $this->availability->assertActive($doctor);
                $slot = $this->assertTargetFree($doctor, $a, CarbonImmutable::instance($r->target_starts_at));
                $old = [$a->starts_at->copy(), $a->ends_at->copy()];
                $a->starts_at = $slot['start']->utc();
                $a->ends_at = $slot['end']->utc();
                $a->reschedule_count++;
                $a->save();
                \App\Services\Consultation\ManageMeetingLink::flagReconfirm($a);
                $this->events->record($a, 'rescheduled', $a->status, $actor, $reason, $old, [$a->starts_at, $a->ends_at]);
            } else {
                $this->events->record($a, $action === 'reject' ? 'reschedule_rejected' : 'reschedule_withdrawn', $a->status, $actor, $reason);
            }
            $r->status = match ($action) {
                'approve' => RescheduleStatus::Approved,
                'reject' => RescheduleStatus::Rejected,
                'withdraw' => RescheduleStatus::Withdrawn,
            };
            $r->resolved_by = $actor->id;
            $r->resolved_at = $now;
            $r->resolution_reason = $reason;
            $r->save();

            return $r;
        });
    }

    /** @return array{start: CarbonImmutable, end: CarbonImmutable} */
    private function assertTargetFree(DoctorProfile $doctor, Appointment $a, CarbonImmutable $target): array
    {
        // Keep the booked duration even if the doctor's slot length changed since (FR-SCH-012).
        $slot = $this->slots->find($doctor, $target, $a->mode, $a->duration_minutes, $a->id);
        if (! $slot) {
            throw new ApiException(409, 'SLOT_UNAVAILABLE', 'The requested time is no longer available.');
        }
        $clash = Appointment::holding()->where('patient_id', $a->patient_id)->whereKeyNot($a->id)->overlapping($slot['start'], $slot['end'])->exists();
        if ($clash) {
            throw new ApiException(409, 'PATIENT_OVERLAP', 'The patient already has an appointment at that time.');
        }

        return $slot;
    }

    /** Free the one-pending-request slot if the old request ran out of time but the job has not run yet. */
    private function expireStale(Appointment $a, CarbonImmutable $now): void
    {
        $a->rescheduleRequests()->where('status', RescheduleStatus::Pending->value)->where('expires_at', '<=', $now)
            ->update(['status' => RescheduleStatus::Expired->value, 'resolved_at' => $now, 'updated_at' => $now]);
    }
}
