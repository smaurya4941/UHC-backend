<?php

namespace App\Enums;

/**
 * Account status (FRD §6, D02-22). Independent of email verification and of doctor
 * verification (FR-AUTH-011). Users are never hard-deleted while history exists.
 *
 * - active:    can log in and act.
 * - suspended: blocked by an admin (temporary, e.g. investigation).
 * - inactive:  closed/deactivated account (left the clinic, duplicate...).
 */
enum UserStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Inactive = 'inactive';
}
