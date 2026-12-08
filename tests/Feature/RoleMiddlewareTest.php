<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RoleMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['api', 'auth:sanctum', 'active', 'role:admin,receptionist'])
            ->get('/api/v1/_test/staff-only', fn () => ['ok' => true]);
    }

    public function test_guest_is_unauthorized(): void
    {
        $this->getJson('/api/v1/_test/staff-only')->assertUnauthorized();
    }

    public function test_patient_is_forbidden(): void
    {
        $this->actingAs(User::factory()->patient()->create(), 'web')
            ->getJson('/api/v1/_test/staff-only')->assertErrorCode('FORBIDDEN', 403);
    }

    public function test_receptionist_and_admin_are_allowed(): void
    {
        $this->actingAs(User::factory()->receptionist()->create(), 'web')
            ->getJson('/api/v1/_test/staff-only')->assertOk();

        $this->actingAs(User::factory()->withRole(Role::Doctor, Role::Admin)->create(), 'web')
            ->getJson('/api/v1/_test/staff-only')->assertOk();
    }
}
