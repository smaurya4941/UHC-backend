<?php

namespace App\Http\Requests\Auth;

use App\Enums\Gender;
use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['phone', 'emergency_contact_phone'] as $field) {
            if ($this->has($field)) {
                $merge[$field] = Phone::normalize($this->input($field));
            }
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:150'],
            'phone' => ['sometimes', 'required', 'string', 'regex:'.Phone::PATTERN],
            // Patient-only fields; ignored for users without a patient profile.
            'date_of_birth' => ['sometimes', 'nullable', 'date', 'before:today', 'after:1900-01-01'],
            'gender' => ['sometimes', 'nullable', Rule::enum(Gender::class)],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'emergency_contact_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['sometimes', 'nullable', 'string', 'regex:'.Phone::PATTERN],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a valid 10-digit Indian mobile number.',
            'emergency_contact_phone.regex' => 'Enter a valid 10-digit Indian mobile number.',
        ];
    }
}
