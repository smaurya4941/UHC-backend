<?php

namespace App\Support;

/**
 * Describes every setting the admin screen may change: group, label, input type and validation.
 * The allow-list of keys itself stays in config('uhc.settings'); a key missing here is shown read-only.
 *
 * Types: int | text | int_list | host_list. `legal.*` versions are read-only on purpose: they are
 * consent evidence and must only change together with the legal text they refer to.
 */
class SettingsCatalog
{
    private const HOST = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i';

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'payment.hold_minutes' => self::int('Booking', 'Time to finish online payment (minutes)', 'The chosen slot is held for the patient while they pay. Unpaid holds free the slot after this time.', 5, 60),
            'booking.min_lead_minutes' => self::int('Booking', 'Earliest bookable slot (minutes from now)', 'Patients cannot book a slot that starts sooner than this.', 0, 10080),
            'booking.advance_days' => self::int('Booking', 'How far ahead patients can book (days)', null, 1, 365),
            'booking.cancel_cutoff_hours' => self::int('Booking', 'Free cancellation until (hours before start)', null, 0, 168),
            'booking.max_reschedules' => self::int('Booking', 'Reschedules allowed per appointment', null, 0, 10),
            'booking.no_show_grace_minutes' => self::int('Booking', 'No-show can be recorded after (minutes)', 'Counted from the start of the appointment.', 0, 120),
            'booking.join_window_minutes' => self::int('Video consultation', 'Join opens before start (minutes)', null, 0, 120),
            'booking.join_close_after_end_minutes' => self::int('Video consultation', 'Join stays open after the end (minutes)', null, 0, 720),
            'booking.link_missing_alert_minutes' => self::int('Video consultation', 'Alert when the video link is still missing (minutes before start)', null, 0, 1440),
            'meeting.max_extension_minutes' => self::int('Video consultation', 'Longest extension a doctor can give (minutes)', null, 0, 240),
            'meeting.allowed_hosts' => [
                'group' => 'Video consultation', 'label' => 'Allowed video-link hosts', 'type' => 'host_list',
                'help' => 'Only links on these domains (and their subdomains) are accepted, for example meet.google.com.',
                'rules' => ['required', 'array', 'min:1', 'max:20'],
            ],
            'prescription.max_upload_kb' => self::int('Prescriptions', 'Largest prescription file (KB)', null, 100, 10240),
            'doctor.invite_hours' => self::int('Doctors', 'Doctor invitation link valid for (hours)', null, 1, 168),
            'doctor.durations' => [
                'group' => 'Doctors', 'label' => 'Consultation lengths doctors can offer (minutes)', 'type' => 'int_list',
                'help' => 'Removing a length stops doctors from choosing it. Existing services keep working until edited.',
                'rules' => ['required', 'array', 'min:1', 'max:10'], 'item' => ['integer', 'between:5,120'],
            ],
            'rental.enquiry_rate_per_hour' => self::int('Rent a Clinic', 'Public enquiries per visitor per hour', null, 1, 100),
            'contact.message_rate_per_hour' => self::int('Contact details', 'Contact-us messages per visitor per hour', null, 1, 100),
            'rental.reservation_hold_hours' => self::int('Rent a Clinic', 'Clinic hold lasts (hours)', null, 1, 336),
            'rental.min_term_months' => self::int('Rent a Clinic', 'Shortest tenancy (months)', null, 1, 60),
            'rental.expiry_reminder_days' => [
                'group' => 'Rent a Clinic', 'label' => 'Remind staff before a tenancy ends (days)', 'type' => 'int_list',
                'help' => 'One reminder is sent for each number of days.',
                'rules' => ['required', 'array', 'min:1', 'max:5'], 'item' => ['integer', 'between:1,365'],
            ],
            'retention.notification_days' => self::int('Data retention', 'Keep notifications for (days)', 'Older in-app notifications and their delivery records are deleted every night. The audit log is never deleted.', 30, 1825),
            'site.contact_phone' => self::text('Contact details', 'Phone number', 5, 30),
            'site.contact_email' => ['group' => 'Contact details', 'label' => 'Email address', 'type' => 'text', 'help' => null, 'rules' => ['required', 'string', 'email:rfc', 'max:120']],
            'site.address' => self::text('Contact details', 'Address', 5, 200),
        ];
    }

    /** Group order for the screen. */
    public static function groups(): array
    {
        return ['Booking', 'Video consultation', 'Prescriptions', 'Doctors', 'Rent a Clinic', 'Data retention', 'Contact details', 'Legal versions'];
    }

    /** Describes one key; unknown-to-catalog keys (the legal versions) are read-only. */
    public static function describe(string $key): array
    {
        $legal = [
            'legal.terms_version' => 'Terms of use version', 'legal.privacy_version' => 'Privacy policy version', 'legal.adult_declaration_version' => 'Adult declaration version',
            'legal.booking_terms_version' => 'Booking terms version', 'legal.rental_contact_consent_version' => 'Rental enquiry consent version',
        ];

        return self::all()[$key] ?? ['group' => 'Legal versions', 'label' => $legal[$key] ?? $key, 'type' => 'text', 'help' => 'Changes only together with the published legal text.', 'readonly' => true];
    }

    public static function isEditable(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    /**
     * Validation rules for one setting, against data shaped `['v' => value]`. Setting keys contain dots, so they
     * cannot be used as validation paths directly; the controller validates each value under the neutral name `v`.
     *
     * @return array<string, mixed>
     */
    public static function rulesFor(string $key): array
    {
        $d = self::all()[$key];
        $rules = ['v' => $d['rules']];
        if (isset($d['item'])) {
            $rules['v.*'] = $d['item'];
        }
        if ($d['type'] === 'host_list') {
            $rules['v.*'] = ['string', 'regex:'.self::HOST];
        }

        return $rules;
    }

    /** Turns validated input into the stored shape (ints, lowercase unique hosts, sorted lists). */
    public static function normalise(string $key, mixed $value): mixed
    {
        return match (self::all()[$key]['type']) {
            'int' => (int) $value,
            'int_list' => self::sorted(array_map('intval', $value), $key === 'rental.expiry_reminder_days'),
            'host_list' => array_values(array_unique(array_map(fn ($h) => strtolower(trim($h)), $value))),
            default => trim((string) $value),
        };
    }

    private static function sorted(array $list, bool $descending): array
    {
        $list = array_values(array_unique($list));
        $descending ? rsort($list) : sort($list);

        return $list;
    }

    private static function int(string $group, string $label, ?string $help, int $min, int $max): array
    {
        return ['group' => $group, 'label' => $label, 'type' => 'int', 'help' => $help, 'min' => $min, 'max' => $max, 'rules' => ['required', 'integer', "between:$min,$max"]];
    }

    private static function text(string $group, string $label, int $min, int $max): array
    {
        return ['group' => $group, 'label' => $label, 'type' => 'text', 'help' => null, 'rules' => ['required', 'string', "min:$min", "max:$max"]];
    }
}
