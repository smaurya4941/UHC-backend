<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phase 10: response headers, nightly retention, go-live preflight. */
class HardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_backend_response_carries_the_defensive_headers(): void
    {
        foreach (['/api/v1/site-info', '/api/v1/doctors/nobody', '/up'] as $path) {
            $res = $this->get($path);
            $res->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'")->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
            $res->assertHeaderMissing('Strict-Transport-Security');
        }
        $this->get('https://localhost/api/v1/site-info')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_purge_removes_only_old_operational_data(): void
    {
        $user = User::factory()->create();
        $make = fn (string $key, $at) => AppNotification::create(['user_id' => $user->id, 'event_key' => $key, 'event' => 'x', 'title' => 'T', 'body' => 'B', 'created_at' => $at]);
        $make('old', now()->subDays(200));
        $make('recent', now()->subDays(10));
        DB::table('idempotency_keys')->count();   // table exists
        DB::table('password_reset_tokens')->insert([['email' => 'old@example.com', 'token' => 'x', 'created_at' => now()->subDays(3)], ['email' => 'new@example.com', 'token' => 'x', 'created_at' => now()]]);

        $this->artisan('uhc:purge-old-data')->assertSuccessful();
        $this->assertSame(['recent'], AppNotification::pluck('event_key')->all());
        $this->assertSame(['new@example.com'], DB::table('password_reset_tokens')->pluck('email')->all());

        Settings::set('retention.notification_days', 5);
        $this->artisan('uhc:purge-old-data')->assertSuccessful();
        $this->assertSame(0, AppNotification::count());
    }

    public function test_the_audit_log_is_never_purged(): void
    {
        DB::table('audit_logs')->insert(['action' => 'old.event', 'created_at' => now()->subYears(5)]);
        $this->artisan('uhc:purge-old-data')->assertSuccessful();
        $this->assertSame(1, DB::table('audit_logs')->count());
    }

    public function test_preflight_fails_on_an_unsafe_setup_and_passes_a_safe_one(): void
    {
        config(['app.debug' => true]);
        $this->artisan('uhc:preflight')->expectsOutputToContain('FAIL  APP_DEBUG is off')->assertFailed();

        config([
            'app.env' => 'production', 'app.debug' => false, 'app.url' => 'https://api.example.com', 'uhc.frontend_url' => 'https://example.com',
            'session.secure' => true, 'session.encrypt' => true, 'uhc.mfa.enforce' => true, 'sanctum.stateful' => ['example.com'],
            'queue.default' => 'database', 'cache.default' => 'database',
        ]);
        // The test database user is root with no password, so exactly those two items still fail; everything else passes.
        $this->artisan('uhc:preflight')->expectsOutputToContain('2 required check(s) failed.')->assertFailed();
    }
}
