<?php

namespace App\Jobs;

use App\Models\NotificationDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends one notification email. At-least-once: SMTP can fail after the server accepted the message,
 * so a retry may deliver a duplicate. Three attempts with back-off; every failure is recorded on the
 * delivery row. This runs after the business transaction has committed and can never undo it.
 */
class DeliverNotificationEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $deliveryId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(): void
    {
        $d = NotificationDelivery::with('notification.user')->find($this->deliveryId);
        if (! $d || $d->status === 'sent' || $d->status === 'skipped') {
            return;
        }
        $n = $d->notification;
        $user = $n?->user;
        if (! $user || ! $user->email || ! $user->email_verified_at || ! $user->isActive()) {
            $d->forceFill(['status' => 'skipped', 'next_attempt_at' => null])->save();

            return;
        }
        $d->increment('attempts');
        $link = $n->link ? config('uhc.frontend_url').$n->link : config('uhc.frontend_url');
        $text = $n->body."\n\nSign in to see the details: ".$link."\n\nUnified Health Clinics";
        try {
            Mail::raw($text, fn ($m) => $m->to($user->email)->subject($n->title));
        } catch (Throwable $e) {
            $d->forceFill(['last_error' => Str::limit(class_basename($e).': '.$e->getMessage(), 190, '')])->save();

            throw $e; // the queue retries with back-off; failed() runs after the last attempt
        }
        $d->forceFill(['status' => 'sent', 'sent_at' => now(), 'next_attempt_at' => null, 'last_error' => null])->save();
    }

    public function failed(Throwable $e): void
    {
        $d = NotificationDelivery::find($this->deliveryId);
        $d?->forceFill(['status' => 'failed', 'last_error' => Str::limit(class_basename($e).': '.$e->getMessage(), 190, '')])->save();
    }
}
