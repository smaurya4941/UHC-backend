<?php

namespace App\Enums;

/**
 * Appointment lifecycle (FRD §6.4). Terminal states never reopen. Check-in is an event, not a status (RULE-APT-05).
 *
 * Prepaid booking (22 Dec 2026): a patient's own booking with a fee starts as AwaitingPayment, which holds the slot
 * until `expires_at` while they pay online. A completed payment turns it into PendingConfirmation (a request for the
 * doctor). Free consultations and staff bookings start as PendingConfirmation (R-07). PendingConfirmation never
 * expires: it waits for the doctor to accept or decline.
 */
enum AppointmentStatus: string
{
    case AwaitingPayment = 'awaiting_payment';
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
        return ! in_array($this, [self::AwaitingPayment, self::PendingConfirmation, self::Confirmed, self::InProgress], true);
    }

    /** @return list<string> values that hold the doctor's time (awaiting payment also needs expires_at > now) */
    public static function holding(): array
    {
        return [self::AwaitingPayment->value, self::PendingConfirmation->value, self::Confirmed->value, self::InProgress->value];
    }
}
