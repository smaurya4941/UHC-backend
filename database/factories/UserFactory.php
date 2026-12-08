<?php

namespace Database\Factories;

use App\Enums\ConsentPurpose;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            // example.com/.net/.org only, so nothing is ever mailed to a real person.
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+91'.fake()->numberBetween(6, 9).fake()->numerify('#########'),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('Password@123'),
            'status' => UserStatus::Active,
            'remember_token' => Str::random(10),
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn () => ['email_verified_at' => null]);
    }

    public function suspended(): static
    {
        return $this->state(fn () => ['status' => UserStatus::Suspended]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['status' => UserStatus::Inactive]);
    }

    /**
     * MFA already set up with the given base32 secret (tests compute codes from it).
     * Recovery codes are left empty; tests that need them call TotpMfa::regenerateRecoveryCodes().
     */
    public function withMfa(?string $secret = null): static
    {
        return $this->state(fn () => [
            'mfa_secret' => $secret ?? (new Google2FA)->generateSecretKey(32),
            'mfa_confirmed_at' => now(),
            'mfa_recovery_codes' => [],
        ]);
    }

    public function withRole(Role ...$roles): static
    {
        return $this->afterCreating(function (User $user) use ($roles) {
            foreach ($roles as $role) {
                $user->assignRole($role);
            }
        });
    }

    /** Patient role + profile + the consent rows self-registration creates. */
    public function patient(): static
    {
        return $this->withRole(Role::Patient)->afterCreating(function (User $user) {
            $profile = $user->patientProfile()->create();
            foreach ([ConsentPurpose::Terms, ConsentPurpose::Privacy, ConsentPurpose::AdultDeclaration] as $purpose) {
                $user->consents()->create([
                    'patient_profile_id' => $profile->id,
                    'purpose' => $purpose,
                    'version' => 'seed',
                    'accepted_at' => now(),
                ]);
            }
        });
    }

    public function doctor(): static
    {
        return $this->withRole(Role::Doctor);
    }

    public function receptionist(): static
    {
        return $this->withRole(Role::Receptionist);
    }

    public function admin(): static
    {
        return $this->withRole(Role::Admin);
    }
}
