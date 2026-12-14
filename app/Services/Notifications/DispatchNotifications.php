<?php

namespace App\Services\Notifications;

use App\Jobs\DeliverNotificationEmail;
use App\Models\Appointment;
use App\Models\AppNotification;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Enums\Role;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns outbox rows (notification_intents) into notifications and deliveries, after the business
 * transaction committed. Re-running is safe: a notification is unique per (user, "intent:<id>").
 * In-app delivery is the notification row itself; email goes through the database queue with retries.
 */
class DispatchNotifications
{
    /** @return int number of intents processed */
    public function run(int $limit = 200): int
    {
        $intents = DB::table('notification_intents')->whereNull('processed_at')->orderBy('id')->limit($limit)->get();
        $count = 0;
        foreach ($intents as $intent) {
            try {
                $this->handle($intent);
                $count++;
            } catch (Throwable $e) {
                // One bad row must not block the rest; it stays unprocessed and is reported.
                report($e);
            }
        }

        return $count;
    }

    private function handle(object $intent): void
    {
        $user = User::with('roleRecords')->find($intent->recipient_id);
        $ref = $intent->appointment_id ? Appointment::whereKey($intent->appointment_id)->value('reference') : null;
        $subject = $intent->subject_ref ? preg_replace('/^[a-z_]+:/', '', $intent->subject_ref) : null;
        $deliveries = [];

        DB::transaction(function () use ($intent, $user, $ref, $subject, &$deliveries) {
            if ($user && $user->isActive()) {
                [$title, $body] = NotificationCatalog::text($intent->event, $ref ?? $subject);
                $link = NotificationCatalog::link($intent->event, $ref, $user->hasRole(Role::Patient) && ! $user->hasRole(Role::Doctor, Role::Receptionist, Role::Admin),
                    $user->hasRole(Role::Doctor), $user->hasRole(Role::Admin), $subject);
                $n = AppNotification::firstOrCreate(
                    ['user_id' => $user->id, 'event_key' => 'intent:'.$intent->id],
                    ['event' => $intent->event, 'title' => $title, 'body' => $body, 'link' => $link],
                );
                if ($n->wasRecentlyCreated) {
                    NotificationDelivery::create(['notification_id' => $n->id, 'channel' => 'in_app', 'status' => 'sent', 'attempts' => 1, 'sent_at' => now()]);
                    $deliveries[] = NotificationDelivery::create(['notification_id' => $n->id, 'channel' => 'email', 'status' => 'pending', 'next_attempt_at' => now()]);
                }
            }
            DB::table('notification_intents')->where('id', $intent->id)->update(['processed_at' => now()]);
        });

        // After commit. A failure here is recorded on the delivery row and never reaches the business action.
        foreach ($deliveries as $d) {
            try {
                DeliverNotificationEmail::dispatch($d->id);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
