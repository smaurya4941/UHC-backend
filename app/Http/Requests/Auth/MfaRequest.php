<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared validation for the MFA self-service endpoints. Which fields are required depends
 * on the route, because sensitive actions need BOTH the password and a current code
 * (re-authentication, Phase 4 §10):
 *
 *   setup             password
 *   confirm           code
 *   recovery-codes    password + code
 *   disable           password + code
 */
class MfaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $needs = match ($this->route()?->getName()) {
            'auth.mfa.setup' => ['password'],
            'auth.mfa.confirm' => ['code'],
            default => ['password', 'code'],
        };

        $rules = [];
        if (in_array('password', $needs, true)) {
            // Laravel's built-in rule: must equal the signed-in user's current password.
            $rules['password'] = ['required', 'string', 'current_password:web'];
        }
        if (in_array('code', $needs, true)) {
            $rules['code'] = ['required', 'string', 'max:12'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return ['password.current_password' => 'The password is incorrect.'];
    }
}
