<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_gets_401_from_me(): void
    {
        $this->getJson('/api/v1/auth/me')->assertErrorCode('UNAUTHENTICATED', 401);
    }

    public function test_me_returns_user_with_all_roles(): void
    {
        $user = User::factory()->withRole(Role::Doctor, Role::Admin)->create();

        $this->actingAs($user, 'web')->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.primary_role', 'admin')
            ->assertJsonCount(2, 'data.roles')
            ->assertJsonMissingPath('data.password');
    }

    public function test_suspended_user_with_live_session_is_rejected(): void
    {
        $user = User::factory()->patient()->suspended()->create();

        $this->actingAs($user, 'web')->getJson('/api/v1/auth/me')->assertErrorCode('ACCOUNT_INACTIVE', 403);
    }

    public function test_inactive_user_with_live_session_is_rejected(): void
    {
        $user = User::factory()->patient()->inactive()->create();

        $this->actingAs($user, 'web')->getJson('/api/v1/auth/me')->assertErrorCode('ACCOUNT_INACTIVE', 403);
    }

    public function test_me_exposes_permissions_and_mfa_flags_but_no_secrets(): void
    {
        $user = User::factory()->patient()->withMfa()->create();

        $this->actingAs($user, 'web')->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.permissions', ['profile.manage_own', 'appointments.book_self', 'appointments.view_own'])
            ->assertJsonPath('data.mfa.enabled', true)
            ->assertJsonPath('data.mfa.required', false)
            ->assertJsonMissingPath('data.mfa_secret')
            ->assertJsonMissingPath('data.mfa_recovery_codes');
    }

    public function test_patient_can_update_profile(): void
    {
        $user = User::factory()->patient()->create();

        $this->actingAs($user, 'web')->patchJson('/api/v1/auth/me', [
            'name' => 'New Name',
            'phone' => '0 9123456780',
            'date_of_birth' => '1990-05-20',
            'gender' => 'female',
        ])->assertOk()
            ->assertJsonPath('data.name', 'New Name')
            ->assertJsonPath('data.phone', '+919123456780')
            ->assertJsonPath('data.patient_profile.date_of_birth', '1990-05-20')
            ->assertJsonPath('data.patient_profile.gender', 'female');
    }

    public function test_profile_update_cannot_change_email_or_status(): void
    {
        $user = User::factory()->patient()->create(['email' => 'keep@example.com']);

        $this->actingAs($user, 'web')->patchJson('/api/v1/auth/me', [
            'email' => 'hacker@example.com',
            'status' => 'suspended',
        ])->assertOk();

        $this->assertSame('keep@example.com', $user->fresh()->email);
        $this->assertTrue($user->fresh()->isActive());
    }

    public function test_password_change_requires_current_password(): void
    {
        $user = User::factory()->patient()->create();

        $this->actingAs($user, 'web')->putJson('/api/v1/auth/password', [
            'current_password' => 'wrong',
            'password' => 'NewSecret@1',
            'password_confirmation' => 'NewSecret@1',
        ])->assertFieldErrors('current_password');

        $this->actingAs($user, 'web')->putJson('/api/v1/auth/password', [
            'current_password' => 'Password@123',
            'password' => 'NewSecret@1',
            'password_confirmation' => 'NewSecret@1',
        ])->assertOk();

        $this->assertTrue(password_verify('NewSecret@1', $user->fresh()->password));
    }
}
