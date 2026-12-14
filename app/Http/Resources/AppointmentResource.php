<?php

namespace App\Http\Resources;

use App\Models\Appointment;
use App\Policies\AppointmentPolicy;
use App\Support\Mask;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One appointment, shaped for whoever is looking (P4-26):
 *  - patient: own booking, doctor details, reason for visit;
 *  - assigned doctor: patient name, reason for visit;
 *  - staff: operational data with contact details (masked in lists), never the reason for visit.
 *
 * Needs `doctor` and `patient.user` loaded; `pendingReschedule` when available.
 *
 * @mixin Appointment
 */
class AppointmentResource extends JsonResource
{
    private bool $detailed = false;

    public function detailed(): static
    {
        $this->detailed = true;

        return $this;
    }

    public function toArray($request): array
    {
        $user = $request->user();
        $policy = app(AppointmentPolicy::class);
        $now = now();
        $this->resource->loadMissing(['meetingLink', 'paymentEvents']);
        $staff = $policy->isStaff($user);
        $status = $this->effectiveStatus($now);
        [$allowed, $blocked] = AppointmentPolicy::summarize(AppointmentPolicy::ACTIONS, fn ($action) => $policy->block($user, $this->resource, $action, $now));
        $patient = $this->patient;
        $phone = $patient->contactPhone();
        $email = $patient->contactEmail();
        $pending = $this->relationLoaded('pendingReschedule') ? $this->pendingReschedule : null;

        return [
            'id' => (string) $this->id,
            'reference' => $this->reference,
            'status' => $status->value,
            'mode' => $this->mode,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
            'duration_minutes' => $this->duration_minutes,
            'fee_minor' => $this->fee_minor,
            'location' => $this->location_snapshot,
            'source' => $this->source->value,
            'expires_at' => $status->value === 'pending_confirmation' ? $this->expires_at->toIso8601String() : null,
            'status_reason' => $this->status_reason,
            'checked_in_at' => $this->checked_in_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'reschedule_count' => $this->reschedule_count,
            'created_at' => $this->created_at->toIso8601String(),
            'doctor' => ['id' => (string) $this->doctor->id, 'slug' => $this->doctor->slug, 'name' => $this->doctor->legal_name],
            'patient' => ['id' => (string) $patient->id, 'name' => $patient->displayName(), 'assisted' => $patient->isAssisted()]
                + ($staff ? [
                    'phone' => $this->detailed ? $phone : Mask::phone($phone),
                    'email' => $this->detailed ? $email : Mask::email($email),
                ] : []),
            'reason_for_visit' => $this->when($this->detailed && $policy->canSeeClinical($user, $this->resource), fn () => $this->reason_for_visit),
            'pending_reschedule' => $pending ? [
                'id' => (string) $pending->id,
                'target_starts_at' => $pending->target_starts_at->toIso8601String(),
                'target_ends_at' => $pending->target_ends_at->toIso8601String(),
                'expires_at' => $pending->expires_at->toIso8601String(),
            ] : null,
            // Phase 8: only flags. The URL, prescription content and payment ledger have their own endpoints.
            'payment_status' => $this->paymentStatus()->value,
            'meeting_link' => $this->mode === 'online' ? ['set' => (bool) $this->meetingLink?->isUsable(), 'reconfirm_needed' => (bool) $this->meetingLink?->reconfirm_needed] : null,
            'allowed_actions' => $allowed,
            'blocked_reason' => (object) $blocked,
        ];
    }
}
