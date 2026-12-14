<?php

namespace App\Http\Requests\Appointments;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /appointments. Self-booking (no patient_id) or assisted booking by staff (patient_id).
 * The quote fields are what the review screen showed; a mismatch returns QUOTE_CHANGED.
 */
class BookAppointmentRequest extends FormRequest
{
    public const ISO_WITH_ZONE = 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

    public function rules(): array
    {
        $assisted = $this->filled('patient_id');

        return [
            'doctor_id' => 'required|integer|min:1',
            'patient_id' => 'sometimes|nullable|integer|min:1',
            'mode' => 'required|in:online,in_clinic',
            'starts_at' => ['required', 'string', self::ISO_WITH_ZONE, 'date'],
            'quoted_fee_minor' => 'required|integer|min:0',
            'quoted_duration_minutes' => 'required|integer|min:1|max:600',
            'consent' => 'accepted',
            'consent_version' => 'required|string|max:40',
            // Clinical content: only the patient enters it (FR-APT-023, RULE-SEC-02).
            'reason_for_visit' => [Rule::prohibitedIf($assisted), 'nullable', 'string', 'max:1000'],
            // "Book & confirm" is a staff action (D02-18).
            'confirm' => [Rule::prohibitedIf(! $assisted), 'sometimes', 'boolean'],
        ];
    }
}
