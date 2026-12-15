<?php

namespace App\Services\Auth;

use App\Enums\ConsentPurpose;
use App\Enums\Role;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;

/**
 * Creates a patient account atomically: user + patient role + empty patient profile +
 * consent evidence (Terms, Privacy, adult declaration) with the text versions accepted.
 */
class RegisterPatient
{
    /**
     * @param  array{name?: string|null, email: string, phone?: string|null, password: string}  $data
     */
    public function handle(array $data, ?string $ip = null): User
    {
        $user = DB::transaction(function () use ($data, $ip) {
            $user = User::create([
                'name' => $data['name'] ?? 'Patient',
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
            ]);

            $user->assignRole(Role::Patient);
            $profile = $user->patientProfile()->create();

            $versions = [
                ConsentPurpose::Terms->value => Settings::get('legal.terms_version'),
                ConsentPurpose::Privacy->value => Settings::get('legal.privacy_version'),
                ConsentPurpose::AdultDeclaration->value => Settings::get('legal.adult_declaration_version'),
            ];
            $now = now();
            foreach ($versions as $purpose => $version) {
                $user->consents()->create([
                    'patient_profile_id' => $profile->id,
                    'purpose' => $purpose,
                    'version' => $version,
                    'accepted_at' => $now,
                    'ip_address' => $ip,
                ]);
            }

            return $user;
        });

        if ($user->requiresEmailVerification()) {
            event(new Registered($user));
        }

        return $user;
    }
}
