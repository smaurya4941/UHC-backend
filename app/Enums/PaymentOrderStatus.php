<?php

namespace App\Enums;

/** State of one Razorpay order (one online payment attempt for an appointment). */
enum PaymentOrderStatus: string
{
    case Created = 'created';   // opened in checkout, not paid yet (it may still be paid later)
    case Paid = 'paid';         // a captured payment settled it
    case Failed = 'failed';     // the last attempt failed; the patient may try again with the same order
}
