<?php

namespace App\Services\Rentals;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Notification intents for rental staff, written in the caller's transaction (outbox).
 * Delivery (dashboard, email) belongs to the notification phase; a failure there can never undo a rental change.
 * Guests have no account, so applicant contact stays a manual, recorded step (decision P4-16).
 */
class RentalEvents
{
    /** One row per active rental administrator. `$subject` e.g. "enquiry:ENQ-2026-123456". Skips duplicates of the same event. */
    public function notifyStaff(string $event, string $subject, ?int $exceptUserId = null): void
    {
        $recipients = User::with('roleRecords')->where('status', 'active')->get()
            ->filter(fn (User $u) => $u->hasPermission(Permission::RentalsManage) && $u->id !== $exceptUserId)->pluck('id');
        $existing = DB::table('notification_intents')->where(['event' => $event, 'subject_ref' => $subject])->pluck('recipient_id')->all();
        $now = now();
        $rows = $recipients->reject(fn ($id) => in_array($id, $existing, true))
            ->map(fn ($id) => ['event' => $event, 'recipient_id' => $id, 'subject_ref' => $subject, 'created_at' => $now])->values()->all();
        if ($rows !== []) {
            DB::table('notification_intents')->insert($rows);
        }
    }
}
