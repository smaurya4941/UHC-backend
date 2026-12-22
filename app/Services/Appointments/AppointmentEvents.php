<?php

namespace App\Services\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentHistory;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Writes the side records of an appointment change, in the caller's transaction:
 * history (FR-APT-017), audit log, and notification intents for the other party
 * (FR-APT-018; delivery is Phase 8). Never pass clinical content as a reason.
 */
class AppointmentEvents
{
    /** Events the patient/doctor should hear about. Check-in, start and complete are not notified. */
    private const NOTIFY = ['created', 'requested', 'confirmed', 'rejected', 'cancelled', 'expired', 'no_show', 'reschedule_requested', 'rescheduled', 'reschedule_rejected', 'reschedule_withdrawn'];

    /**
     * @param  array{0: CarbonInterface, 1: CarbonInterface}|null  $oldTimes
     * @param  array{0: CarbonInterface, 1: CarbonInterface}|null  $newTimes
     */
    public function record(Appointment $a, string $event, ?AppointmentStatus $from, ?User $actor, ?string $reason = null, ?array $oldTimes = null, ?array $newTimes = null): void
    {
        AppointmentHistory::create([
            'appointment_id' => $a->id,
            'actor_id' => $actor?->id,
            'event' => $event,
            'from_status' => $from?->value,
            'to_status' => $a->status->value,
            'old_starts_at' => $oldTimes[0] ?? null,
            'old_ends_at' => $oldTimes[1] ?? null,
            'new_starts_at' => $newTimes[0] ?? null,
            'new_ends_at' => $newTimes[1] ?? null,
            'reason' => $reason,
        ]);

        Audit::record('appointment.'.$event, $a,
            $from ? ['status' => $from->value] : null,
            ['status' => $a->status->value, 'reference' => $a->reference] + ($newTimes ? ['starts_at' => $newTimes[0]->toIso8601String()] : []),
            $reason, $actor?->id);

        if (in_array($event, self::NOTIFY, true)) {
            // The doctor never hears about an unpaid hold (requested_at is set once it reaches them).
            $doctorId = $a->wasRequested() ? $a->doctor->user_id : null;
            $recipients = array_unique(array_filter([$a->patient->user_id, $doctorId], fn ($id) => $id !== null && $id !== $actor?->id));
            $now = now();
            DB::table('notification_intents')->insert(array_map(fn ($id) => [
                'event' => 'appointment.'.$event, 'recipient_id' => $id, 'appointment_id' => $a->id, 'created_at' => $now,
            ], array_values($recipients)));
        }
    }
}
