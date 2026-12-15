<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\User;
use App\Notifications\QueuedVerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'email' => 'Asha.Verma@Example.com',
            'password' => 'Secret@123',
            'accept_terms' => true,
            'adult_declaration' => true,
        ], $overrides);
    }

    public function test_patient_can_register_and_is_logged_in(): void
    {
        config(['uhc.patient_email_verification_required' => false]);
        Notification::fake();

        $response = $this->postJson('/api/v1/auth/register', $this->payload());

        $response->assertCreated()
            ->assertJsonPath('data.email', 'asha.verma@example.com')
            ->assertJsonPath('data.name', 'Patient')
            ->assertJsonPath('data.phone', null)
            ->assertJsonPath('data.roles', ['patient'])
            ->assertJsonPath('data.email_verified', false)
            ->assertJsonPath('data.email_verification_required', false)
            ->assertJsonPath('message', 'Account created.');

        $user = User::where('email', 'asha.verma@example.com')->firstOrFail();
        $this->assertTrue($user->hasRole(Role::Patient));
        $this->assertNotNull($user->patientProfile);
        $this->assertEqualsCanonicalizing(
            ['terms', 'privacy', 'adult_declaration'],
            $user->consents->map(fn ($c) => $c->purpose->value)->all(),
        );
        $this->assertDatabaseHas('consents', [
            'user_id' => $user->id,
            'patient_profile_id' => $user->patientProfile->id,
            'purpose' => 'terms',
            'version' => config('uhc.settings')['legal.terms_version'],
        ]);
        $this->assertAuthenticatedAs($user, 'web');

        Notification::assertNothingSent();
    }

    public function test_registration_sends_verification_when_reenabled_and_accepts_a_mobile(): void
    {
        config(['uhc.patient_email_verification_required' => true]);
        Notification::fake();

        $this->postJson('/api/v1/auth/register', $this->payload(['phone' => '98765 43210']))
            ->assertCreated()
            ->assertJsonPath('data.phone', '+919876543210')
            ->assertJsonPath('data.email_verified', false)
            ->assertJsonPath('data.email_verification_required', true);

        Notification::assertSentTo(User::where('email', 'asha.verma@example.com')->firstOrFail(), QueuedVerifyEmail::class);
    }

    public function test_email_must_be_unique_case_insensitively(): void
    {
        User::factory()->create(['email' => 'asha.verma@example.com']);

        $this->postJson('/api/v1/auth/register', $this->payload())
            ->assertFieldErrors('email');
    }

    #[DataProvider('invalidPayloads')]
    public function test_registration_validation(array $overrides, string $field): void
    {
        $this->postJson('/api/v1/auth/register', $this->payload($overrides))
            ->assertUnprocessable()
            ->assertFieldErrors($field);

        $this->assertDatabaseCount('users', 0);
    }

    public static function invalidPayloads(): array
    {
        return [
            'weak password' => [['password' => 'password', 'password_confirmation' => 'password'], 'password'],
            'password mismatch' => [['password_confirmation' => 'Other@123'], 'password'],
            'invalid phone' => [['phone' => '12345'], 'phone'],
            'landline-like phone' => [['phone' => '2212345678'], 'phone'],
            'terms not accepted' => [['accept_terms' => false], 'accept_terms'],
            'adult declaration missing' => [['adult_declaration' => null], 'adult_declaration'],
            'adult declaration refused' => [['adult_declaration' => false], 'adult_declaration'],
            'bad email' => [['email' => 'not-an-email'], 'email'],
        ];
    }

    public function test_client_cannot_inject_roles_or_status(): void
    {
        Notification::fake();

        $this->postJson('/api/v1/auth/register', $this->payload([
            'roles' => ['admin'],
            'status' => 'active',
            'email_verified_at' => now()->toDateTimeString(),
            'mfa_secret' => 'AAAAAAAAAAAAAAAA',
        ]))->assertCreated()->assertJsonPath('data.roles', ['patient'])->assertJsonPath('data.email_verified', false);

        $this->assertNull(User::where('email', 'asha.verma@example.com')->first()->mfa_secret);
    }
}
