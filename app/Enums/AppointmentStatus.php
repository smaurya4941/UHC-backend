<?php

namespace App\Enums;

/**
 * Appointment lifecycle (FRD §6.4). Creation always yields PendingConfirmation (R-07).
 * Terminal states never reopen. Check-in is an event, not a status (RULE-APT-05).
 */
enum AppointmentStatus: string
{
    case PendingConfirmation = 'pending_confirmation';
    case Confirmed = 'confirmed';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case NoShow = 'no_show';

    public function isTerminal(): bool
    {
        return ! in_array($this, [self::PendingConfirmation, self::Confirmed, self::InProgress], true);
    }

    /** @return list<string> values that hold the doctor's time (pending also needs expires_at > now) */
    public static function holding(): array
    {
        return [self::PendingConfirmation->value, self::Confirmed->value, self::InProgress->value];
    }
}
