<?php

namespace App\Http\Requests\Appointments;

use App\Enums\Gender;
use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /patients: reception creates a record for a patient without a login (FR-REC-001).
 * Adults only (D02-16): staff confirm the patient is 18 or older.
 */
class AssistedPatientRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'phone' => Phone::normalize($this->input('phone')),
            'email' => is_string($this->input('email')) ? mb_strtolower(trim($this->input('email'))) : $this->input('email'),
        ]);
    }

    public function rules(): array
    {
        return [
            'full_name' => 'required|string|min:2|max:150',
            'phone' => ['required', 'string', 'regex:'.Phone::PATTERN],
            'email' => 'nullable|email|max:254',
            'date_of_birth' => 'nullable|date_format:Y-m-d|before_or_equal:'.now('Asia/Kolkata')->subYears(18)->toDateString(),
            'gender' => ['nullable', Rule::enum(Gender::class)],
            'adult_confirmed' => 'accepted',
            // Send true after reviewing POSSIBLE_DUPLICATE matches to create a separate record anyway.
            'confirm_new' => 'sometimes|boolean',
        ];
    }

    public function messages(): array
    {
        return ['date_of_birth.before_or_equal' => 'Bookings are available for adult patients only.'];
    }
}
