<?php

namespace App\Http\Requests\Payments;

use Illuminate\Foundation\Http\FormRequest;

/** POST /appointments/{reference}/payment/verify: the three values Razorpay Checkout hands to the browser. */
class VerifyOnlinePaymentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'razorpay_order_id' => ['required', 'string', 'max:40', 'regex:/^order_[A-Za-z0-9]+$/'],
            'razorpay_payment_id' => ['required', 'string', 'max:40', 'regex:/^pay_[A-Za-z0-9]+$/'],
            'razorpay_signature' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]+$/'],
        ];
    }
}
