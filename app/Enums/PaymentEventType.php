<?php

namespace App\Enums;

enum PaymentEventType: string
{
    case Received = 'received';
    case Reversed = 'reversed';
    case Refunded = 'refunded';
}
