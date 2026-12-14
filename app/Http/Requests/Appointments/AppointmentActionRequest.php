<?php

namespace App\Http\Requests\Appointments;

use Illuminate\Foundation\Http\FormRequest;

/** POST /appointments/{reference}/{action} and POST /reschedules/{id}/{action}. */
class AppointmentActionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'reason' => 'nullable|string|max:500',
            'readiness_confirmed' => 'sometimes|boolean',
        ];
    }
}
