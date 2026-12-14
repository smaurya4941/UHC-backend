<?php

namespace App\Enums;

/** How money reached the clinic. No gateway exists (D-02): staff record what they received. */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case Upi = 'upi';
    case CardOffline = 'card_offline';
    case Other = 'other';
}
