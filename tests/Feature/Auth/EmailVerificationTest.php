<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\QueuedVerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function signedPath(User $user, ?string $hash = null): string
    {
        return URL::temporarySignedRoute('auth.verification.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => $hash ?? sha1($user->email),
        ], absolute: false);
    }

    public function test_signed_link_verifies_email_without_login(): void
    {
        $user = User::factory()->unverified()->create();

        $this->getJson($this->signedPath($user))->assertOk();

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_tampered_signature_is_rejected(): void
    {
        $user = User::factory()->unverified()->create();

        $this->getJson($this->signedPath($user).'x')->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_wrong_hash_is_rejected(): void
    {
        $user = User::factory()->unverified()->create();

        $this->getJson($this->signedPath($user, sha1('other@example.com')))->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_verification_email_links_to_frontend(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();

        $this->actingAs($user, 'web')->postJson('/api/v1/auth/email/verification-notification')->assertOk();

        Notification::assertSentTo($user, QueuedVerifyEmail::class, function (QueuedVerifyEmail $n) use ($user) {
            $url = $n->toMail($user)->actionUrl;

            return str_starts_with($url, 'http://localhost:3000/verify-email?u=');
        });
    }
}
