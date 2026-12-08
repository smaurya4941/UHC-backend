<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_permission_is_a_gate(): void
    {
        foreach (Permission::cases() as $permission) {
            $this->assertTrue(Gate::has($permission->value), $permission->value);
        }
    }

    public function test_role_matrix_matches_phase_2(): void
    {
        $patient = User::factory()->patient()->create();
        $doctor = User::factory()->doctor()->create();
        $reception = User::factory()->receptionist()->create();
        $admin = User::factory()->admin()->create();

        $this->assertTrue($patient->hasPermission(Permission::AppointmentsBookSelf));
        $this->assertFalse($patient->hasPermission(Permission::PatientsSearch));

        $this->assertTrue($doctor->hasPermission(Permission::ConsultationsConduct));
        $this->assertFalse($doctor->hasPermission(Permission::PaymentsRecord), 'D02-20: doctors do not record payments');

        $this->assertTrue($reception->hasPermission(Permission::PaymentsRecord));
        $this->assertFalse($reception->hasPermission(Permission::PaymentsCorrect), 'P-27/28 admin only');
        $this->assertFalse($reception->hasPermission(Permission::ConsultationsConduct), 'RULE-SEC-02');

        $this->assertTrue($admin->hasPermission(Permission::SettingsManage));
        $this->assertFalse($admin->hasPermission(Permission::ConsultationsConduct), 'admin gets no clinical access by role');
    }

    public function test_multi_role_user_gets_the_union(): void
    {
        $owner = User::factory()->withRole(Role::Doctor, Role::Admin)->create();

        $this->assertTrue($owner->hasPermission(Permission::ConsultationsConduct));
        $this->assertTrue($owner->hasPermission(Permission::UsersManage));
    }

    public function test_inactive_user_passes_no_gate(): void
    {
        $admin = User::factory()->admin()->suspended()->create();

        $this->assertFalse(Gate::forUser($admin)->allows(Permission::SettingsManage->value));
    }

    private function registerSettingsRoute(): void
    {
        Route::middleware(['api', 'auth:sanctum', 'active', 'can:settings.manage'])
            ->get('/api/v1/_test/settings', fn () => ['ok' => true]);
    }

    // One user per test: the Sanctum guard caches the user for the life of the app instance.
    public function test_can_middleware_blocks_roles_without_the_permission(): void
    {
        $this->registerSettingsRoute();

        $this->actingAs(User::factory()->receptionist()->create(), 'web')
            ->getJson('/api/v1/_test/settings')->assertErrorCode('FORBIDDEN', 403);
    }

    public function test_can_middleware_allows_roles_with_the_permission(): void
    {
        $this->registerSettingsRoute();

        $this->actingAs(User::factory()->admin()->create(), 'web')
            ->getJson('/api/v1/_test/settings')->assertOk();
    }
}
