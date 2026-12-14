<?php

namespace App\Services\Consultation;

use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\MeetingLink;
use App\Models\User;
use App\Enums\AppointmentStatus;
use App\Enums\ConsultationMode;
use App\Policies\AppointmentPolicy;
use App\Services\Notifications\NotificationIntents;
use App\Support\Audit;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Meeting links (FR-VID). The assigned doctor pastes a link from an allowed provider; the server never
 * opens it, never generates a placeholder, and never lets the URL leave the two places that may show it:
 * the doctor's own view and the patient's view inside the join window.
 */
class ManageMeetingLink
{
    public function __construct(private AppointmentPolicy $policy) {}

    /** @return array{0: string, 1: string} provider key and the cleaned URL */
    public function validate(string $raw): array
    {
        $fail = fn (string $m) => new ApiException(422, 'INVALID_MEETING_URL', $m, ['url' => [$m]]);
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 500 || preg_match('/[\s\x00-\x1F\x7F]/', $raw)) {
            throw $fail('Enter a valid meeting link.');
        }
        $parts = parse_url($raw);
        if (! $parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw $fail('The meeting link must start with https://.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw $fail('The meeting link must not contain a username or password.');
        }
        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            throw $fail('The meeting link must use the standard secure port.');
        }
        $host = strtolower(rtrim($parts['host'], '.'));
        $allowed = array_map('strtolower', (array) Settings::get('meeting.allowed_hosts'));
        $ok = false;
        foreach ($allowed as $h) {
            if ($host === $h || str_ends_with($host, '.'.$h)) {
                $ok = true;
                break;
            }
        }
        if (! $ok) {
            throw $fail('Use a link from an approved provider: '.implode(', ', $allowed).'.');
        }
        $provider = match (true) {
            str_contains($host, 'meet.google.') => 'google_meet',
            str_contains($host, 'zoom.') => 'zoom',
            str_contains($host, 'teams.') => 'teams',
            default => 'other',
        };

        return [$provider, $raw];
    }

    public function opensAt(Appointment $a): CarbonInterface
    {
        return $a->starts_at->copy()->subMinutes((int) Settings::get('booking.join_window_minutes'));
    }

    /** End + grace, or the doctor's extension if that is later. */
    public function closesAt(Appointment $a, ?MeetingLink $link): CarbonInterface
    {
        $base = $a->ends_at->copy()->addMinutes((int) Settings::get('booking.join_close_after_end_minutes'));

        return $link?->extended_until && $link->extended_until->gt($base) ? $link->extended_until->copy() : $base;
    }

    /** not_set | not_open | open | closed (what the patient may do right now). */
    public function state(Appointment $a, ?MeetingLink $link, ?CarbonInterface $now = null): string
    {
        $now ??= now();
        if (! $link || ! $link->isUsable()) {
            return 'not_set';
        }
        if (! in_array($a->status, [AppointmentStatus::Confirmed, AppointmentStatus::InProgress], true)) {
            return 'closed';
        }

        return $now->lt($this->opensAt($a)) ? 'not_open' : ($now->gt($this->closesAt($a, $link)) ? 'closed' : 'open');
    }

    /**
     * What this user may see. Staff get a flag only; the patient gets the URL only while the window is open;
     * the assigned doctor gets it while the appointment is still live. Everyone else: 404 (caller).
     *
     * @return array<string, mixed>
     */
    public function view(User $user, Appointment $a): array
    {
        if ($a->mode !== ConsultationMode::Online->value) {
            throw new ApiException(409, 'NOT_ONLINE', AppointmentPolicy::message('NOT_ONLINE'));
        }
        $a->loadMissing('meetingLink');
        $link = $a->meetingLink?->isUsable() ? $a->meetingLink : null;
        $state = $this->state($a, $link);
        $base = ['set' => $link !== null, 'reconfirm_needed' => (bool) $link?->reconfirm_needed];

        if ($this->policy->isAssignedDoctor($user, $a)) {
            $live = in_array($a->status, [AppointmentStatus::Confirmed, AppointmentStatus::InProgress], true);

            return $base + [
                'provider' => $link?->provider,
                'url' => $link && $live ? $link->url : null,
                'opens_at' => $this->opensAt($a)->toIso8601String(),
                'closes_at' => $this->closesAt($a, $link)->toIso8601String(),
                'extended_until' => $link?->extended_until?->toIso8601String(),
            ];
        }
        if ($this->policy->isOwner($user, $a)) {
            return $base + [
                'state' => $state,
                'provider' => $state === 'open' ? $link->provider : null,
                'url' => $state === 'open' ? $link->url : null,
                'opens_at' => $this->opensAt($a)->toIso8601String(),
                'closes_at' => $this->closesAt($a, $link)->toIso8601String(),
            ];
        }

        return $base; // staff: a flag, never the URL
    }

    public function set(User $actor, Appointment $appointment, string $url): MeetingLink
    {
        [$provider, $clean] = $this->validate($url);

        return DB::transaction(function () use ($actor, $appointment, $provider, $clean) {
            $doctor = DoctorProfile::whereKey($appointment->doctor_id)->lockForUpdate()->firstOrFail();
            $a = Appointment::with('patient')->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            $a->setRelation('doctor', $doctor);
            $this->guard($actor, $a, 'set_meeting_link');

            $link = MeetingLink::where('appointment_id', $a->id)->lockForUpdate()->first();
            $changed = ! $link || $link->url !== $clean || $link->revoked_at !== null;
            $link ??= new MeetingLink(['appointment_id' => $a->id]);
            $created = ! $link->exists;
            $link->fill(['provider' => $provider, 'url' => $clean, 'revoked_at' => null, 'reconfirm_needed' => false, 'set_by' => $actor->id])->save();

            // The URL itself is never audited or announced: only the provider and the fact.
            Audit::record($created ? 'meeting_link.set' : 'meeting_link.updated', $a, null, ['provider' => $provider, 'reference' => $a->reference], null, $actor->id);
            if ($changed) {
                NotificationIntents::add($created ? 'meeting_link.set' : 'meeting_link.updated', [$a->patient->user_id], $a, null, $actor->id);
            }

            return $link;
        });
    }

    public function extend(User $actor, Appointment $appointment, int $minutes): MeetingLink
    {
        $max = (int) Settings::get('meeting.max_extension_minutes');
        if ($minutes < 1 || $minutes > $max) {
            throw new ApiException(422, 'INVALID_EXTENSION', 'Extend by 1 to '.$max.' minutes.', ['minutes' => ['Extend by 1 to '.$max.' minutes.']]);
        }

        return DB::transaction(function () use ($actor, $appointment, $minutes) {
            $doctor = DoctorProfile::whereKey($appointment->doctor_id)->lockForUpdate()->firstOrFail();
            $a = Appointment::with('patient')->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            $a->setRelation('doctor', $doctor);
            $this->guard($actor, $a, 'extend_meeting_link');
            $link = MeetingLink::where('appointment_id', $a->id)->lockForUpdate()->firstOrFail();
            // Measured from the normal close, so repeating the request does not keep stretching the window.
            $link->extended_until = $a->ends_at->copy()->addMinutes((int) Settings::get('booking.join_close_after_end_minutes') + $minutes);
            $link->save();
            Audit::record('meeting_link.extended', $a, null, ['minutes' => $minutes, 'reference' => $a->reference], null, $actor->id);

            return $link;
        });
    }

    /** After an approved reschedule: keep the link, ask the doctor to confirm it again (FR-VID-010). */
    public static function flagReconfirm(Appointment $a): void
    {
        MeetingLink::where('appointment_id', $a->id)->update(['reconfirm_needed' => true]);
    }

    private function guard(User $actor, Appointment $a, string $action): void
    {
        if ($code = $this->policy->block($actor, $a, $action, CarbonImmutable::now())) {
            throw new ApiException(AppointmentPolicy::status($code), $code, AppointmentPolicy::message($code));
        }
    }
}
