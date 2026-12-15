<?php

namespace App\Http\Resources;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in user's own view of their account. Never contains MFA secrets or
 * recovery codes, only flags. `permissions` drive navigation in the UI; the API
 * re-checks every one of them (UI hiding is not security).
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'email_verified' => $this->hasVerifiedEmail(),
            'email_verification_required' => $this->requiresEmailVerification(),
            'status' => $this->status->value,
            'roles' => array_map(fn (Role $r) => $r->value, $this->roles()),
            'primary_role' => $this->primaryRole()?->value,
            'permissions' => array_map(fn (Permission $p) => $p->value, $this->permissions()),
            'mfa' => [
                'enabled' => $this->hasMfaEnabled(),
                'required' => $this->requiresMfa(),
                'setup_required' => $this->needsMfaSetup(),
                'recovery_codes_remaining' => $this->hasMfaEnabled() ? count($this->mfa_recovery_codes ?? []) : null,
            ],
            'patient_profile' => $this->whenLoaded('patientProfile', fn () => $this->patientProfile ? [
                'date_of_birth' => $this->patientProfile->date_of_birth?->toDateString(),
                'gender' => $this->patientProfile->gender?->value,
                'address' => $this->patientProfile->address,
                'emergency_contact_name' => $this->patientProfile->emergency_contact_name,
                'emergency_contact_phone' => $this->patientProfile->emergency_contact_phone,
            ] : null),
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
