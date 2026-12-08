<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** Cross-cutting API rules from Phase 4 §11 (reviewed in r1.1). */
class ApiContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_response_has_a_request_id_that_matches_the_error_body(): void
    {
        $response = $this->getJson('/api/v1/auth/me')->assertUnauthorized();

        $id = $response->headers->get('X-Request-Id');
        $this->assertTrue(Str::isUuid($id));
        $response->assertJsonPath('error.request_id', $id)
            ->assertJsonStructure(['error' => ['code', 'message', 'fields', 'request_id']]);
    }

    public function test_a_valid_incoming_request_id_is_reused_and_junk_is_replaced(): void
    {
        $uuid = (string) Str::uuid();
        $this->withHeader('X-Request-Id', $uuid)->getJson('/api/v1/site-info')->assertHeader('X-Request-Id', $uuid);

        $other = $this->withHeader('X-Request-Id', "evil\nlog-line")->getJson('/api/v1/site-info')->headers->get('X-Request-Id');
        $this->assertTrue(Str::isUuid($other));
    }

    public function test_unknown_route_is_a_generic_404(): void
    {
        $this->getJson('/api/v1/does-not-exist')
            ->assertErrorCode('NOT_FOUND', 404)
            ->assertJsonPath('error.message', 'Resource not found.');
    }

    public function test_server_errors_never_leak_internals(): void
    {
        config(['app.debug' => false]);
        Route::middleware('api')->get('/api/v1/_test/boom', fn () => throw new RuntimeException('SQLSTATE secret path C:\\x'));

        $response = $this->getJson('/api/v1/_test/boom')->assertErrorCode('SERVER_ERROR', 500);

        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $response->assertJsonMissingPath('error.debug');
    }

    public function test_bearer_tokens_are_not_accepted(): void
    {
        // V1 is cookie-session only (D-05); a bearer header must never authenticate or crash.
        $this->withHeaders(['Origin' => '', 'Referer' => '', 'Authorization' => 'Bearer 1|abcdef'])
            ->getJson('/api/v1/auth/me')
            ->assertErrorCode('UNAUTHENTICATED', 401);
    }

    public function test_ids_are_strings_in_json(): void
    {
        $user = User::factory()->patient()->create();

        $this->actingAs($user, 'web')->getJson('/api/v1/auth/me')->assertJsonPath('data.id', (string) $user->id);
    }
}
