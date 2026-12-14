<?php

namespace App\Http\Requests\Consultation;

use Illuminate\Foundation\Http\FormRequest;

/** POST /payments/{id}/reverse and /refund. Re-authentication: the admin's current password. */
class CorrectPaymentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'reason' => 'required|string|min:5|max:500',
            'password' => 'required|string|max:200',
        ];
    }
}
