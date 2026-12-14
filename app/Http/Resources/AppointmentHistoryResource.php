<?php

namespace App\Http\Resources;

use App\Models\Appointment;
use App\Models\AppointmentHistory;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A safe history event. Actors are shown by role (patient, doctor, clinic, system);
 * names are shown to staff only.
 *
 * @mixin AppointmentHistory
 */
class AppointmentHistoryResource extends JsonResource
{
    public function __construct($resource, private Appointment $appointment, private bool $staff)
    {
        parent::__construct($resource);
    }

    public function toArray($request): array
    {
        $actor = match (true) {
            $this->actor_id === null => 'system',
            $this->actor_id === $this->appointment->patient->user_id => 'patient',
            $this->actor_id === $this->appointment->doctor->user_id => 'doctor',
            default => 'clinic',
        };

        return [
            'event' => $this->event,
            'from_status' => $this->from_status,
            'to_status' => $this->to_status,
            'actor' => $actor,
            'actor_name' => $this->when($this->staff, fn () => $this->actor?->name),
            'old_starts_at' => $this->old_starts_at?->toIso8601String(),
            'old_ends_at' => $this->old_ends_at?->toIso8601String(),
            'new_starts_at' => $this->new_starts_at?->toIso8601String(),
            'new_ends_at' => $this->new_ends_at?->toIso8601String(),
            'reason' => $this->reason,
            'at' => $this->created_at->toIso8601String(),
        ];
    }
}
