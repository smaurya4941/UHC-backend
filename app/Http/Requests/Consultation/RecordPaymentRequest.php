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
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'reference' => 'nullable|string|max:80',
            'note' => 'nullable|string|max:255',
            'received_at' => 'nullable|date',
        ];
    }
}
