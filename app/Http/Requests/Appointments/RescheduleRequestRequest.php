<?php

namespace App\Http\Requests\Appointments;

use Illuminate\Foundation\Http\FormRequest;

/** POST /appointments/{reference}/reschedules. */
class RescheduleRequestRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'target_starts_at' => ['required', 'string', BookAppointmentRequest::ISO_WITH_ZONE, 'date'],
            'reason' => 'nullable|string|max:500',
        ];
    }
}
