<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MfaResetCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_reason_is_required(): void
    {
        $user = User::factory()->admin()->withMfa()->create();

        $this->artisan('uhc:mfa-reset', ['email' => $user->email])->assertExitCode(2);

        $this->assertTrue($user->fresh()->hasMfaEnabled());
    }

    public function test_reset_clears_mfa_ends_sessions_and_is_audited(): void
    {
        $user = User::factory()->admin()->withMfa()->create();
        DB::table('sessions')->insert(['id' => 's1', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->artisan('uhc:mfa-reset', ['email' => strtoupper($user->email), '--reason' => 'Lost phone, ID checked'])
            ->assertSuccessful();

        $this->assertFalse($user->fresh()->hasMfaEnabled());
        $this->assertTrue($user->fresh()->needsMfaSetup());
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'auth.mfa_reset_by_operator',
            'entity_id' => (string) $user->id,
            'actor_id' => null,
            'reason' => 'Lost phone, ID checked',
        ]);
    }
}
