<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\QueuedResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_unknown_and_known_emails_get_identical_responses(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'known@example.com']);

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'known@example.com'])->assertOk()->json();
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk()->json();

        $this->assertSame($known, $unknown);
    }

    public function test_password_can_be_reset_with_emailed_token(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'known@example.com']);

        DB::table('sessions')->insert(['id' => 'other-device', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'known@example.com']);

        $token = null;
        Notification::assertSentTo($user, QueuedResetPassword::class, function (QueuedResetPassword $n) use (&$token, $user) {
            $token = $n->token;

            return str_starts_with($n->toMail($user)->actionUrl, 'http://localhost:3000/reset-password?token=');
        });

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => 'known@example.com',
            'password' => 'BrandNew@9',
            'password_confirmation' => 'BrandNew@9',
        ])->assertOk();

        $this->assertTrue(password_verify('BrandNew@9', $user->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]); // signed out everywhere
    }

    public function test_invalid_token_is_rejected(): void
    {
        User::factory()->create(['email' => 'known@example.com']);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => 'bogus',
            'email' => 'known@example.com',
            'password' => 'BrandNew@9',
            'password_confirmation' => 'BrandNew@9',
        ])->assertFieldErrors('email');
    }
}
