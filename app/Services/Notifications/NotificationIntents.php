<?php

namespace App\Services\Notifications;

use App\Models\Appointment;
use Illuminate\Support\Facades\DB;

/**
 * Writes outbox rows (notification_intents) in the caller's transaction. Delivery happens later and
 * can never undo the business change (FR-NOT). Never put clinical content, meeting URLs or secrets
 * anywhere near an intent: it only names an event, a recipient and what the event is about.
 */
class NotificationIntents
{
    /**
     * @param  iterable<int|null>  $recipientIds  null entries (guests, assisted patients) are skipped
     */
    public static function add(string $event, iterable $recipientIds, ?Appointment $appointment = null, ?string $subject = null, ?int $exceptUserId = null): void
    {
        $ids = collect($recipientIds)->filter(fn ($id) => $id !== null && $id !== $exceptUserId)->unique()->values();
        if ($ids->isEmpty()) {
            return;
        }
        $now = now();
        DB::table('notification_intents')->insert($ids->map(fn ($id) => [
            'event' => $event, 'recipient_id' => $id, 'appointment_id' => $appointment?->id, 'subject_ref' => $subject, 'created_at' => $now,
        ])->all());
    }

    /** Staff who may manage appointments (reception and admin). */
    public static function staffIds(): array
    {
        return \App\Models\User::with('roleRecords')->where('status', 'active')->get()
            ->filter(fn ($u) => $u->hasPermission(\App\Enums\Permission::AppointmentsManage))->pluck('id')->all();
    }
}
