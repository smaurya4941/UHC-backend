<?php

namespace App\Http\Requests\Rentals;

use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/allocations. Actor, tenant verification state and resulting status are decided on the server. */
class CreateAllocationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'clinic_id' => 'required|integer|min:1',
            'tenant_id' => 'required|integer|min:1',
            'enquiry_id' => 'nullable|integer|min:1',
            'reservation_id' => 'nullable|integer|min:1',
            'starts_on' => 'required|date_format:Y-m-d',
            'ends_on' => 'required|date_format:Y-m-d|after:starts_on',
            'rent_minor' => 'required|integer|min:0|max:100000000000',
            'deposit_minor' => 'required|integer|min:0|max:100000000000',
            'inclusions' => 'required|string|min:2|max:2000',
            'agreement_reference' => 'required|string|min:3|max:150',
            // The "agreement signed offline" checkbox (FR-ALL-004). The time defaults to now when not sent.
            'agreement_confirmed' => 'required|boolean',
            'agreement_confirmed_at' => 'nullable|date|before_or_equal:now',
            'reason' => 'nullable|string|max:500',
        ];
    }
}
