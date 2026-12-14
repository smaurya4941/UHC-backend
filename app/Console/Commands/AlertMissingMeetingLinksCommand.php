<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Enums\ConsultationMode;
use App\Models\Appointment;
use App\Models\MeetingLink;
use App\Services\Notifications\NotificationIntents;
use App\Support\Settings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Alerts the doctor and reception when an online appointment is about to start with no link (FR-VID). Once per appointment and person. */
class AlertMissingMeetingLinksCommand extends Command
{
    protected $signature = 'uhc:alert-missing-meeting-links';

    protected $description = 'Alert doctors and reception about confirmed online appointments that start soon and have no video link.';

    public function handle(): int
    {
        $now = now();
        $horizon = $now->copy()->addMinutes((int) Settings::get('booking.link_missing_alert_minutes'));
        $linked = MeetingLink::whereNull('revoked_at')->select('appointment_id');
        $due = Appointment::with('doctor')->where('status', AppointmentStatus::Confirmed->value)->where('mode', ConsultationMode::Online->value)
            ->where('starts_at', '>', $now)->where('starts_at', '<=', $horizon)->whereNotIn('id', $linked)->get();
        $staff = $due->isEmpty() ? [] : NotificationIntents::staffIds();
        $sent = 0;
        foreach ($due as $a) {
            $already = DB::table('notification_intents')->where(['event' => 'meeting_link.missing', 'appointment_id' => $a->id])->pluck('recipient_id')->all();
            $recipients = array_diff(array_unique(array_merge([$a->doctor->user_id], $staff)), $already);
            NotificationIntents::add('meeting_link.missing', $recipients, $a);
            $sent += count($recipients);
        }
        $this->info("Queued $sent alert(s).");

        return self::SUCCESS;
    }
}
