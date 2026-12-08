<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * Email verification link pointing at the Next.js frontend.
 *
 * The backend signs a RELATIVE path (host-independent, because requests arrive
 * through the frontend proxy). The frontend page /verify-email receives that
 * path in `?u=` and calls it.
 */
class QueuedVerifyEmail extends VerifyEmail implements ShouldQueue
{
    use Queueable;

    public function __construct()
    {
        $this->afterCommit();
    }

    protected function verificationUrl($notifiable): string
    {
        $signedPath = URL::temporarySignedRoute(
            'auth.verification.verify',
            Carbon::now()->addMinutes(config('auth.verification.expire', 60)),
            [
                'id' => $notifiable->getKey(),
                'hash' => sha1($notifiable->getEmailForVerification()),
            ],
            absolute: false,
        );

        return config('uhc.frontend_url').'/verify-email?u='.urlencode($signedPath);
    }
}
