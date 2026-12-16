<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/** Phase 10.4: rate limits on public routes, signed-in routes and uploads; one message for every password-reset failure. */
class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const VISITOR = '203.0.113.7';

    private function visitor(string $ip = self::VISITOR): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    public function test_public_searches_stop_after_sixty_a_minute_per_visitor(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->visitor()->getJson('/api/v1/doctors')->assertOk();
        }
        $this->visitor()->getJson('/api/v1/doctors')->assertErrorCode('TOO_MANY_REQUESTS', 429);
        $this->visitor()->getJson('/api/v1/clinics')->assertErrorCode('TOO_MANY_REQUESTS', 429);   // same bucket for every search route
        $this->visitor()->getJson('/api/v1/facilities')->assertOk();                               // plain reads have their own, larger bucket
        $this->visitor('203.0.113.8')->getJson('/api/v1/doctors')->assertOk();                        // another visitor is not affected
    }

    public function test_plain_public_reads_stop_after_three_hundred_a_minute(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $this->visitor()->getJson('/api/v1/facilities')->assertOk();
        }
        $this->visitor()->getJson('/api/v1/facilities')->assertErrorCode('TOO_MANY_REQUESTS', 429);
        $this->visitor()->getJson('/api/v1/site-info')->assertErrorCode('TOO_MANY_REQUESTS', 429);
    }

    public function test_calls_from_our_own_server_are_not_counted(): void
    {
        // Next.js server-side rendering reaches the backend from loopback with no client address.
        for ($i = 0; $i < 70; $i++) {
            $this->getJson('/api/v1/doctors')->assertOk();
        }
    }

    public function test_the_csrf_cookie_route_is_limited_too(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $this->visitor()->get('/sanctum/csrf-cookie')->assertNoContent();
        }
        $this->visitor()->get('/sanctum/csrf-cookie')->assertStatus(429);
    }

    public function test_a_signed_in_account_is_limited_per_account(): void
    {
        $this->actingAs(User::factory()->create(), 'sanctum');
        for ($i = 0; $i < 240; $i++) {
            $this->getJson('/api/v1/notifications')->assertOk();
        }
        $this->getJson('/api/v1/notifications')->assertErrorCode('TOO_MANY_REQUESTS', 429);
    }

    public function test_upload_routes_have_a_per_account_limit(): void
    {
        foreach (['POST /api/v1/doctor/profile/upload', 'POST /api/v1/admin/clinics/1/images', 'POST /api/v1/appointments/UHC-1/prescriptions'] as $route) {
            [$method, $uri] = explode(' ', $route);
            $middleware = app('router')->getRoutes()->match(Request::create($uri, $method))->gatherMiddleware();
            $this->assertContains('throttle:20,1', $middleware, $route);
        }
    }

    public function test_reset_password_gives_one_message_for_unknown_email_and_bad_token(): void
    {
        User::factory()->create(['email' => 'known@example.com']);
        $body = fn (string $email) => ['token' => 'bogus', 'email' => $email, 'password' => 'BrandNew@9', 'password_confirmation' => 'BrandNew@9'];

        $known = $this->postJson('/api/v1/auth/reset-password', $body('known@example.com'))->assertFieldErrors('email');
        $unknown = $this->postJson('/api/v1/auth/reset-password', $body('nobody@example.com'))->assertFieldErrors('email');

        $this->assertSame($known->json('error.fields.email.0'), $unknown->json('error.fields.email.0'));
    }
}
