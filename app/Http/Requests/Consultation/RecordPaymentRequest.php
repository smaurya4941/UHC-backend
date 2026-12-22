<?php

namespace App\Http\Requests\Consultation;

use App\Enums\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /appointments/{reference}/payments. Amount is integer paise and must equal the fee snapshot. */
class RecordPaymentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'amount_minor' => 'required|integer|min:1',
            // Online (razorpay) receipts are written only by the payment service, never typed in by staff.
            'method' => ['required', Rule::in(PaymentMethod::manual())],
            'reference' => 'nullable|string|max:80',
            'note' => 'nullable|string|max:255',
            'received_at' => 'nullable|date',
        ];
    }
}
