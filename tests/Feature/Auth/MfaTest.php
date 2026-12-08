<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Auth\TotpMfa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class MfaTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    /** TOTP code for the current 30-s step plus $offset steps (the verifier accepts ±1). */
    private function code(string $secret = self::SECRET, int $offset = 0): string
    {
        $g = new Google2FA;

        return $g->oathTotp($secret, $g->getTimestamp() + $offset);
    }

    // ---------------------------------------------------------------- setup

    public function test_setup_requires_the_current_password(): void
    {
        $user = User::factory()->admin()->create();

        $this->actingAs($user, 'web')->postJson('/api/v1/auth/mfa/setup', ['password' => 'wrong'])
            ->assertFieldErrors('password');

        $this->assertNull($user->fresh()->mfa_secret);
    }

    public function test_full_setup_flow_returns_qr_then_recovery_codes(): void
    {
        $user = User::factory()->admin()->create();

        $setup = $this->actingAs($user, 'web')
            ->postJson('/api/v1/auth/mfa/setup', ['password' => 'Password@123'])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonStructure(['data' => ['secret', 'otpauth_url', 'qr_svg']]);

        $secret = $setup->json('data.secret');
        $this->assertStringStartsWith('otpauth://totp/UHC:', $setup->json('data.otpauth_url'));
        $this->assertStringContainsString('<svg', $setup->json('data.qr_svg'));
        $this->assertFalse($user->fresh()->hasMfaEnabled(), 'not active until confirmed');

        // Secret is encrypted at rest, never stored in plain text.
        $raw = \DB::table('users')->where('id', $user->id)->value('mfa_secret');
        $this->assertNotSame($secret, $raw);

        $this->postJson('/api/v1/auth/mfa/confirm', ['code' => '000000'])->assertFieldErrors('code');

        $confirm = $this->postJson('/api/v1/auth/mfa/confirm', ['code' => $this->code($secret)])
            ->assertOk()
            ->assertJsonCount(8, 'data.recovery_codes')
            ->assertJsonPath('data.user.mfa.enabled', true)
            ->assertJsonPath('data.user.mfa.setup_required', false);

        $this->assertMatchesRegularExpression('/^[A-Z2-9]{5}-[A-Z2-9]{5}$/', $confirm->json('data.recovery_codes.0'));
        $this->assertTrue($user->fresh()->hasMfaEnabled());
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa_enabled', 'entity_id' => (string) $user->id, 'actor_id' => $user->id]);
    }

    public function test_setup_is_refused_when_already_enabled(): void
    {
        $user = User::factory()->admin()->withMfa(self::SECRET)->create();

        $this->actingAs($user, 'web')->postJson('/api/v1/auth/mfa/setup', ['password' => 'Password@123'])
            ->assertErrorCode('MFA_ALREADY_ENABLED', 409);
    }

    public function test_confirm_without_setup_is_a_conflict(): void
    {
        $this->actingAs(User::factory()->admin()->create(), 'web')
            ->postJson('/api/v1/auth/mfa/confirm', ['code' => '123456'])
            ->assertErrorCode('MFA_SETUP_NOT_STARTED', 409);
    }

    // ---------------------------------------------------------------- sign-in challenge

    public function test_login_with_mfa_needs_a_second_step(): void
    {
        $user = User::factory()->admin()->withMfa(self::SECRET)->create(['email' => 'a@example.com']);

        $this->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'Password@123'])
            ->assertOk()
            ->assertExactJson(['data' => ['mfa_required' => true]]);

        $this->assertGuest('web');

        $this->postJson('/api/v1/auth/mfa/challenge', ['code' => '000000'])->assertFieldErrors('code');
        $this->assertGuest('web');

        $this->postJson('/api/v1/auth/mfa/challenge', ['code' => $this->code()])
            ->assertOk()
            ->assertJsonPath('data.id', (string) $user->id);

        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_a_code_cannot_be_used_twice(): void
    {
        $user = User::factory()->admin()->withMfa(self::SECRET)->create();
        $mfa = app(TotpMfa::class);
        $code = $this->code();

        $this->assertTrue($mfa->verify($user, $code));
        $this->assertFalse($mfa->verify($user->fresh(), $code), 'replay of the same step is rejected');
        $this->assertTrue($mfa->verify($user->fresh(), $this->code(offset: 1)), 'the next step still works');
    }

    public function test_challenge_without_password_step_is_rejected(): void
    {
        $this->postJson('/api/v1/auth/mfa/challenge', ['code' => '123456'])
            ->assertErrorCode('MFA_CHALLENGE_EXPIRED', 401);
    }

    public function test_challenge_expires_after_five_minutes(): void
    {
        User::factory()->admin()->withMfa(self::SECRET)->create(['email' => 'a@example.com']);
        $this->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'Password@123']);

        $this->travel(6)->minutes();

        $this->postJson('/api/v1/auth/mfa/challenge', ['code' => $this->code()])
            ->assertErrorCode('MFA_CHALLENGE_EXPIRED', 401);
        $this->assertGuest('web');
    }

    public function test_user_suspended_between_steps_cannot_finish(): void
    {
        $user = User::factory()->admin()->withMfa(self::SECRET)->create(['email' => 'a@example.com']);
        $this->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'Password@123']);

        $user->forceFill(['status' => 'suspended'])->save();

        $this->postJson('/api/v1/auth/mfa/challenge', ['code' => $this->code()])
            ->assertErrorCode('MFA_CHALLENGE_EXPIRED', 401);
    }

    public function test_challenge_is_rate_limited(): void
    {
        User::factory()->admin()->withMfa(self::SECRET)->create(['email' => 'a@example.com']);
        $this->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'Password@123']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/mfa/challenge', ['code' => '000000'])->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/mfa/challenge', ['code' => $this->code()])
            ->assertErrorCode('TOO_MANY_REQUESTS', 429);
    }

    public function test_recovery_code_signs_in_once(): void
    {
        $user = User::factory()->admin()->withMfa(self::SECRET)->create(['email' => 'a@example.com']);
        $codes = app(TotpMfa::class)->regenerateRecoveryCodes($user);

        $this->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'Password@123']);
        // Lower-case and without the dash is accepted too.
        $this->postJson('/api/v1/auth/mfa/challenge', ['recovery_code' => strtolower(str_replace('-', '', $codes[0]))])
            ->assertOk()
            ->assertJsonPath('data.mfa.recovery_codes_remaining', 7);

        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa_recovery_code_used', 'actor_id' => $user->id]);

        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'Password@123']);
        $this->postJson('/api/v1/auth/mfa/challenge', ['recovery_code' => $codes[0]])
            ->assertFieldErrors('recovery_code');
    }

    // ---------------------------------------------------------------- managing MFA

    public function test_regenerating_recovery_codes_needs_password_and_code(): void
    {
        $user = User::factory()->admin()->withMfa(self::SECRET)->create();
        $old = app(TotpMfa::class)->regenerateRecoveryCodes($user);

        $this->actingAs($user, 'web')
            ->postJson('/api/v1/auth/mfa/recovery-codes', ['password' => 'Password@123', 'code' => '000000'])
            ->assertFieldErrors('code');

        $new = $this->postJson('/api/v1/auth/mfa/recovery-codes', ['password' => 'Password@123', 'code' => $this->code()])
            ->assertOk()->json('data.recovery_codes');

        $this->assertCount(8, $new);
        $this->assertFalse(app(TotpMfa::class)->useRecoveryCode($user->fresh(), $old[0]), 'old codes stop working');
    }

    public function test_privileged_user_cannot_turn_mfa_off(): void
    {
        $user = User::factory()->receptionist()->withMfa(self::SECRET)->create();

        $this->actingAs($user, 'web')
            ->deleteJson('/api/v1/auth/mfa', ['password' => 'Password@123', 'code' => $this->code()])
            ->assertErrorCode('MFA_REQUIRED_FOR_ROLE', 403);

        $this->assertTrue($user->fresh()->hasMfaEnabled());
    }

    public function test_patient_may_turn_optional_mfa_off(): void
    {
        $user = User::factory()->patient()->withMfa(self::SECRET)->create();

        $this->actingAs($user, 'web')
            ->deleteJson('/api/v1/auth/mfa', ['password' => 'Password@123', 'code' => $this->code()])
            ->assertOk()
            ->assertJsonPath('data.mfa.enabled', false);

        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa_disabled', 'entity_id' => (string) $user->id]);
    }

    // ---------------------------------------------------------------- enforcement (`mfa` middleware)

    private function registerAppRoute(): void
    {
        Route::middleware(['api', 'auth:sanctum', 'active', 'mfa'])->get('/api/v1/_test/app', fn () => ['ok' => true]);
    }

    public function test_privileged_user_without_mfa_is_sent_to_setup(): void
    {
        $this->registerAppRoute();

        foreach (['admin', 'receptionist', 'doctor'] as $role) {
            $this->app['auth']->forgetGuards(); // the sanctum guard caches the previous user
            $user = User::factory()->{$role}()->create();

            $this->actingAs($user, 'web')->getJson('/api/v1/_test/app')->assertErrorCode('MFA_SETUP_REQUIRED', 403);
            // Their own account endpoints still work, so they can finish setup.
            $this->getJson('/api/v1/auth/me')->assertOk()
                ->assertJsonPath('data.id', (string) $user->id)
                ->assertJsonPath('data.mfa.setup_required', true);
        }
    }

    public function test_privileged_user_with_mfa_and_patient_without_mfa_pass(): void
    {
        $this->registerAppRoute();

        $this->actingAs(User::factory()->admin()->withMfa()->create(), 'web')->getJson('/api/v1/_test/app')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs(User::factory()->patient()->create(), 'web')->getJson('/api/v1/_test/app')->assertOk();
    }

    public function test_enforcement_can_be_switched_off_by_config(): void
    {
        $this->registerAppRoute();
        config(['uhc.mfa.enforce' => false]);

        $this->actingAs(User::factory()->admin()->create(), 'web')->getJson('/api/v1/_test/app')->assertOk();
    }
}
