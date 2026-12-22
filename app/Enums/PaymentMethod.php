<?php

namespace App\Enums;

/**
 * How money reached the clinic. Staff record cash, UPI and card payments they received in person; `razorpay` is an
 * online payment made by the patient while booking (22 Dec 2026) and is written only by the payment service.
 */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case Upi = 'upi';
    case CardOffline = 'card_offline';
    case Other = 'other';
    case Razorpay = 'razorpay';

    /** Methods staff may choose when recording a payment by hand. */
    public static function manual(): array
    {
        return [self::Cash->value, self::Upi->value, self::CardOffline->value, self::Other->value];
    }
}
