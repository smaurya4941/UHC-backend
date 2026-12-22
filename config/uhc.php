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

    // Simplified Rent a Clinic: only public enquiry form + admin enquiry list. true restores the full workflow routes.
    'rentals_full' => (bool) env('UHC_RENTALS_FULL', false),

    // Simplified doctor onboarding: admin creates and publishes doctors by hand; no credential review, documents or
    // photo approval. true restores the full verification workflow (all code is still in place).
    'doctor_verification' => (bool) env('UHC_DOCTOR_VERIFICATION', false),

    // Prepaid booking (22 Dec 2026, owner decision): a patient who books online pays the consultation fee through
    // Razorpay before the request reaches the doctor. Free consultations and staff (assisted) bookings skip payment.
    // false = the old flow (request first, pay at the clinic). phpunit.xml sets it false so the Phase 7 tests keep
    // covering the core booking rules; tests/Feature/Payments covers the prepaid flow.
    'prepaid_booking' => (bool) env('UHC_PREPAID_BOOKING', true),

    // A payment that arrives after the hold ended is still accepted if the slot is free, for this long; after that the
    // hold is closed for good and a late payment is flagged for a manual refund (refund module not built yet).
    'payment_late_grace_minutes' => 60,

    'frontend_url' => rtrim(env('FRONTEND_URL', 'http://localhost:3000'), '/'),

    'patient_email_verification_required' => (bool) env('PATIENT_EMAIL_VERIFICATION_REQUIRED', false),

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

    // How long a successful Idempotency-Key result is replayed (r1.0 §11, provisional).
    'idempotency_ttl_hours' => 168,

    'settings' => [
        // Versions of the legal texts a user accepts; stored with each consent row.
        'legal.terms_version' => 'draft-2026-12',
        'legal.privacy_version' => 'draft-2026-12',
        'legal.adult_declaration_version' => 'v1',
        'legal.booking_terms_version' => 'v1',

        // A request no longer expires (22 Dec 2026): it waits until the doctor accepts or declines it.
        // Prepaid booking: how long the chosen slot is held while the patient pays online.
        'payment.hold_minutes' => 15,
        'booking.min_lead_minutes' => 60,
        'booking.advance_days' => 30,
        'doctor.invite_hours' => 48,
        'doctor.durations' => [10, 15, 20, 30, 45, 60],
        'booking.cancel_cutoff_hours' => 2,
        'booking.max_reschedules' => 2,
        'booking.join_window_minutes' => 15,
        // A no-show may be recorded only this long after the start (D02-06).
        'booking.no_show_grace_minutes' => 15,

        // Phase 8 (G-08): meeting links, prescriptions.
        // The patient may open the link until this long after the end (a doctor may extend it, up to the maximum below).
        'booking.join_close_after_end_minutes' => 60,
        'booking.link_missing_alert_minutes' => 30,
        'meeting.max_extension_minutes' => 60,
        // Host names (and their subdomains) a meeting link may point to. Admin-editable (OQ-11).
        'meeting.allowed_hosts' => ['meet.google.com', 'zoom.us', 'teams.microsoft.com', 'teams.live.com'],
        'prescription.max_upload_kb' => 5120,

        'rental.enquiry_rate_per_hour' => 5,
        // Contact-us form: accepted messages per visitor IP per hour (spam guard).
        'contact.message_rate_per_hour' => 5,
        // A reservation is a short hold while the offline agreement is prepared (D02-12).
        'rental.reservation_hold_hours' => 48,
        // Shortest tenancy an allocation may record (FR-ALL-015).
        'rental.min_term_months' => 1,
        // Days before a tenancy ends on which staff are reminded.
        'rental.expiry_reminder_days' => [30, 7],
        // Version of the contact-consent text shown on the public rental form.
        'legal.rental_contact_consent_version' => 'v1',

        // Phase 10: how long delivered notifications are kept (the audit log is never purged).
        'retention.notification_days' => 180,

        'site.contact_phone' => '+91 99999 18600',
        'site.contact_email' => 'Unifiedhealthclinics@gmail.com',
        'site.address' => 'C-02, DLF Alameda Central, Sector 73, Gurugram',
    ],
];
