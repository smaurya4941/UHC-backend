<?php

namespace App\Enums;

/** What a row in `consents` is evidence of. Versions come from Settings (legal.*_version). */
enum ConsentPurpose: string
{
    case Terms = 'terms';
    case Privacy = 'privacy';
    // "I am 18 or older" (FR-AUTH-001 r1.1, D02-16). Minors are not supported until a guardian process exists.
    case AdultDeclaration = 'adult_declaration';
    // Booking review: cancellation policy, fee and emergency disclaimer (FR-APT-002/003).
    case BookingTerms = 'booking_terms';
}
