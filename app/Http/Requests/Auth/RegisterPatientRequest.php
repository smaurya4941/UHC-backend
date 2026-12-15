<?php

namespace App\Http\Requests\Auth;

use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterPatientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => is_string($this->email) ? mb_strtolower(trim($this->email)) : $this->email,
            'phone' => Phone::normalize($this->phone),
            'name' => is_string($this->name) ? trim($this->name) : $this->name,
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'min:2', 'max:150'],
            'email' => ['required', 'string', 'email:rfc', 'max:254', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'regex:'.Phone::PATTERN],
            'password' => ['required', Password::min(8)->mixedCase()->numbers(), Rule::when($this->has('password_confirmation'), 'confirmed')],
            'accept_terms' => ['accepted'],
            // FR-AUTH-001 (r1.1): self-registration is for adults only (D02-16).
            'adult_declaration' => ['accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a valid 10-digit Indian mobile number.',
            'accept_terms.accepted' => 'You must accept the Terms and Privacy Policy.',
            'adult_declaration.accepted' => 'You must confirm that you are 18 or older. For a minor, please contact UHC reception.',
            'email.unique' => 'An account with this email already exists.',
        ];
    }
}
