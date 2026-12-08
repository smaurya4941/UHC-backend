<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_log_in_with_valid_credentials(): void
    {
        $user = User::factory()->patient()->create(['email' => 'p@example.com']);

        $this->postJson('/api/v1/auth/login', ['email' => 'P@Example.com', 'password' => 'Password@123'])
            ->assertOk()
            ->assertJsonPath('data.id', (string) $user->id)
            ->assertJsonPath('data.primary_role', 'patient');

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_wrong_password_is_rejected_with_generic_message(): void
    {
        User::factory()->create(['email' => 'p@example.com']);

        $this->postJson('/api/v1/auth/login', ['email' => 'p@example.com', 'password' => 'wrong'])
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.email.0', 'These credentials do not match our records.');

        $this->assertGuest('web');
    }

    public function test_suspended_user_cannot_log_in(): void
    {
        User::factory()->suspended()->create(['email' => 's@example.com']);

        $this->postJson('/api/v1/auth/login', ['email' => 's@example.com', 'password' => 'Password@123'])
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.email.0', 'These credentials do not match our records.');

        $this->assertGuest('web');
    }

    public function test_login_is_throttled_after_five_failed_attempts(): void
    {
        User::factory()->create(['email' => 'p@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => 'p@example.com', 'password' => 'wrong'])->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/login', ['email' => 'p@example.com', 'password' => 'Password@123'])
            ->assertErrorCode('TOO_MANY_ATTEMPTS', 429);
    }

    public function test_inactive_user_cannot_log_in(): void
    {
        User::factory()->inactive()->create(['email' => 'i@example.com']);

        $this->postJson('/api/v1/auth/login', ['email' => 'i@example.com', 'password' => 'Password@123'])
            ->assertFieldErrors('email');

        $this->assertGuest('web');
    }

    public function test_unknown_email_gets_the_same_generic_error(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'Password@123'])
            ->assertFieldErrors('email')
            ->assertJsonPath('error.fields.email.0', 'These credentials do not match our records.');
    }

    public function test_user_can_log_out(): void
    {
        $user = User::factory()->patient()->create();

        $this->actingAs($user, 'web')->postJson('/api/v1/auth/logout')->assertNoContent();

        $this->assertGuest('web');
    }
}
