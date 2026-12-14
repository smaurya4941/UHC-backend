<?php

namespace App\Http\Resources;

use App\Models\RescheduleRequest;
use App\Policies\AppointmentPolicy;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A reschedule request with its appointment summary. Needs `appointment.doctor` and
 * `appointment.patient.user` loaded.
 *
 * @mixin RescheduleRequest
 */
class RescheduleRequestResource extends JsonResource
{
    public function toArray($request): array
    {
        $user = $request->user();
        $policy = app(AppointmentPolicy::class);
        $now = now();
        [$allowed, $blocked] = AppointmentPolicy::summarize(AppointmentPolicy::REQUEST_ACTIONS, fn ($action) => $policy->requestBlock($user, $this->resource, $action, $now));

        return [
            'id' => (string) $this->id,
            'status' => $this->effectiveStatus($now)->value,
            'target_starts_at' => $this->target_starts_at->toIso8601String(),
            'target_ends_at' => $this->target_ends_at->toIso8601String(),
            'expires_at' => $this->expires_at->toIso8601String(),
            'reason' => $this->reason,
            'requested_by_me' => $this->requested_by === $user->id,
            'resolution_reason' => $this->resolution_reason,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'appointment' => new AppointmentResource($this->appointment),
            'allowed_actions' => $allowed,
            'blocked_reason' => (object) $blocked,
        ];
    }
}
