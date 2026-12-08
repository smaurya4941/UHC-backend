<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class StaffAccountRequest extends FormRequest
{
    public function rules(): array
    {
        if ($this->isMethod('PATCH')) {
            return [
                'action' => 'required|in:roles,status,resend', 'roles' => 'present_if:action,roles|array', 'roles.*' => 'distinct|in:admin,receptionist',
                'status' => 'required_if:action,status|in:active,inactive,suspended', 'reason' => 'required_unless:action,resend|string|max:500',
            ];
        }
        if ($this->routeIs('invitation.accept')) {
            return ['token' => 'required|string|size:64', 'password' => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()]];
        }

        return [
            'name' => 'required|string|max:150', 'email' => 'required|email|max:254|unique:users,email', 'phone' => 'nullable|regex:/^\+91\d{10}$/',
            'specializations' => 'array', 'specializations.*' => 'distinct|exists:specializations,id,active,1',
            'roles' => ($this->routeIs('admin.onboard') ? 'prohibited' : 'required').'|array|min:1', 'roles.*' => 'distinct|in:admin,receptionist',
        ];
    }
}
