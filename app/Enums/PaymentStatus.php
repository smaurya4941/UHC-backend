<?php

namespace App\Enums;

/** Derived from the ordered payment events; independent of the appointment status (FR-PAY). */
enum PaymentStatus: string
{
    case NotRequired = 'not_required';
    case Unpaid = 'unpaid';
    case Paid = 'paid';
    case Reversed = 'reversed';
    case Refunded = 'refunded';
}
