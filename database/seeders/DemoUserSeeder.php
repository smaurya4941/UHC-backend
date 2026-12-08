<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Fixed demo logins (all with password "Password@123") plus random patients.
 * Domains are *.example.com, which can never receive real email.
 *
 * Staff accounts have NO two-step verification: on first sign-in they are sent to
 * Account → Security to set it up with an authenticator app (MFA_ENFORCED=true).
 */
class DemoUserSeeder extends Seeder
{
    public const DEMO_PASSWORD = 'Password@123';

    public function run(): void
    {
        $accounts = [
            ['UHC Admin', 'admin@uhc.example.com', [Role::Admin]],
            ['Reception Desk 1', 'reception1@uhc.example.com', [Role::Receptionist]],
            ['Reception Desk 2', 'reception2@uhc.example.com', [Role::Receptionist]],
            ['Demo Patient', 'patient@uhc.example.com', [Role::Patient]],
        ];

        foreach ($accounts as [$name, $email, $roles]) {
            if (User::where('email', $email)->exists()) {
                continue;
            }

            $factory = User::factory();
            $factory = in_array(Role::Patient, $roles, true)
                ? $factory->patient()
                : $factory->withRole(...$roles);
            $factory->create(['name' => $name, 'email' => $email]);
        }

        // Random fictional patients (100 total, per the dev-data plan).
        $missing = 100 - User::withRole(Role::Patient)->count();
        if ($missing > 0) {
            User::factory()->count($missing)->patient()->create();
        }
    }
}
