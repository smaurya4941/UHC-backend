<?php

/*
|--------------------------------------------------------------------------
| UHC business configuration
|--------------------------------------------------------------------------
| `settings` holds DEFAULTS for admin-changeable policies. A row in the
| `settings` table with the same key overrides the default at runtime
| (see App\Support\Settings). Values come from the assumption register
| in docs/reference/assumptions-and-decisions.md.
*/

return [

    'frontend_url' => rtrim(env('FRONTEND_URL', 'http://localhost:3000'), '/'),

    // Slots are generated and displayed in this timezone; the DB stores UTC.
    'business_timezone' => env('BUSINESS_TIMEZONE', 'Asia/Kolkata'),

    /*
    | Multi-factor authentication (TOTP) for privileged roles (Phase 5, NFR-22).
    | Security policy, so it is env/config only: never an admin-editable setting.
    | `enforce` = privileged users without MFA can sign in but only reach their
    | account security page until they finish setup (API code MFA_SETUP_REQUIRED).
    */
    'mfa' => [
        'enforce' => (bool) env('MFA_ENFORCED', true),
        'roles' => ['admin', 'receptionist', 'doctor'],
        'issuer' => env('MFA_ISSUER', 'UHC'),
        // How long a password-verified login may wait for its MFA code.
        'challenge_ttl_minutes' => 5,
        'recovery_codes' => 8,
    ],

    'settings' => [
        // Versions of the legal texts a user accepts; stored with each consent row.
        'legal.terms_version' => 'draft-2026-12',
        'legal.privacy_version' => 'draft-2026-12',
        'legal.adult_declaration_version' => 'v1',

        'booking.pending_expiry_minutes' => 120,
        'booking.min_lead_minutes' => 60,
        'booking.advance_days' => 30,
        'doctor.invite_hours' => 48,
        'doctor.durations' => [10, 15, 20, 30, 45, 60],
        'booking.cancel_cutoff_hours' => 2,
        'booking.max_reschedules' => 2,
        'booking.join_window_minutes' => 15,

        'rental.enquiry_rate_per_hour' => 5,

        'site.contact_phone' => '+91 120 000 0000',
        'site.contact_email' => 'care@uhc.example.com',
        'site.address' => 'UHC Medical Centre, Sector 62, Noida, Uttar Pradesh 201309',
    ],
];
