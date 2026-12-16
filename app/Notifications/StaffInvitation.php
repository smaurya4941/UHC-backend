<?php

namespace App\Notifications;

use App\Enums\Role;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StaffInvitation extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(private string $token, private int $validHours = 48)
    {
        $this->afterCommit();
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $doctor = $notifiable->hasRole(Role::Doctor);
        $url = config('uhc.frontend_url').'/set-password#'.rawurlencode($this->token);

        return (new MailMessage)
            ->subject($doctor ? 'Your Unified Health Clinics doctor account is ready' : 'Your Unified Health Clinics staff account is ready')
            ->greeting('Hello '.$notifiable->name.',')
            ->line($doctor
                ? 'Unified Health Clinics has created a doctor account for you. Set your password to sign in, complete your profile and set your consultation hours.'
                : 'Unified Health Clinics has created a staff account for you. Set your password to activate it.')
            ->action('Set your password', $url)
            ->line("This link works for {$this->validHours} hours and can be used once. After that, ask the clinic team to send a new invitation.")
            ->line('If you were not expecting this email, you can ignore it. Nothing happens until the password is set.')
            ->salutation("Regards,\nUnified Health Clinics");
    }
}
