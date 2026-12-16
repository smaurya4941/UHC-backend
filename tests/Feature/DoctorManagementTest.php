<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\DoctorProfile;
use App\Models\User;
use App\Notifications\StaffInvitation;
use Carbon\CarbonImmutable;
use Database\Seeders\DoctorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DoctorManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_photo_moderation_and_publication_require_weekly_hours(): void
    {
        $d = $this->seeded();
        config(['uhc.mfa.enforce' => false]);
        $this->sign($d->user);
        $this->change($d, 'upload', ['kind' => 'photo', 'file' => UploadedFile::fake()->image('portrait.png', 40, 40)], false)->assertOk()->assertJsonPath('data.photo_pending', true)->assertJsonPath('data.published', false);
        $this->get('/api/v1/doctors/'.$d->slug.'/photo')->assertNotFound();
        $admin = $this->administrator();
        $this->change($d, 'publish')->assertErrorCode('PROFILE_INCOMPLETE', 409);
        $this->change($d, 'approve_photo')->assertOk();
        $this->change($d, 'publish')->assertOk();
        $this->get('/api/v1/doctors/'.$d->slug.'/photo')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->sign($d->user);
        foreach (range(1, 5) as $day) {
            $this->putJson('/api/v1/doctor/schedule', ['version' => $d->fresh()->version, 'weekday' => $day, 'intervals' => []])->assertOk();
        }
        $this->sign($admin);
        $this->change($d, 'publish')->assertErrorCode('AVAILABILITY_REQUIRED', 409);
    }

    public function test_staff_roles_specializations_and_email_change(): void
    {
        Notification::fake();
        $admin = $this->administrator();
        $this->postJson('/api/v1/admin/users', ['name' => 'Demo Desk', 'email' => 'desk@uhc.example.com', 'roles' => ['receptionist']])->assertCreated();
        $staff = User::where('email', 'desk@uhc.example.com')->firstOrFail();
        $this->patchJson('/api/v1/admin/users/'.$staff->id, ['action' => 'roles', 'roles' => ['admin', 'receptionist'], 'reason' => 'Dual duty'])->assertNoContent();
        $this->patchJson('/api/v1/admin/users/'.$admin->id, ['action' => 'roles', 'roles' => ['receptionist'], 'reason' => 'Handover'])->assertErrorCode('LAST_ADMIN', 409);
        $id = $this->postJson('/api/v1/admin/specializations', ['name' => 'Demo Specialty', 'active' => true])->assertOk()->json('data.id');
        $this->putJson('/api/v1/admin/specializations/'.$id, ['name' => 'Demo Specialty', 'active' => false])->assertOk();
        $this->getJson('/api/v1/specializations')
            ->assertJsonFragment(['name' => 'Dentistry', 'slug' => 'dentistry'])
            ->assertJsonMissing(['id' => $id]);
        $d = $this->seeded();
        $this->putJson('/api/v1/admin/specializations/'.$d->specializations()->first()->id, ['name' => 'In use', 'active' => false])->assertOk();
        $this->assertNull($d->fresh()->published_at);
        $this->assertSame(1, $d->specializations()->count());
        config(['uhc.mfa.enforce' => false]);
        $this->sign($d->user);
        $this->putJson('/api/v1/auth/email', ['email' => 'changed@uhc.example.com', 'current_password' => 'incorrect'])->assertFieldErrors('current_password');
        $this->putJson('/api/v1/auth/email', ['email' => 'changed@uhc.example.com', 'current_password' => 'Password@123'])->assertNoContent();
        $this->assertFalse($d->user->fresh()->hasVerifiedEmail());
        $this->getJson('/api/v1/doctors/'.$d->slug)->assertNotFound();
    }

    public function test_invalid_upload_service_and_filter_inputs(): void
    {
        $d = $this->seeded();
        config(['uhc.mfa.enforce' => false]);
        $this->sign($d->user);
        $this->change($d, 'upload', ['kind' => 'registration', 'file' => UploadedFile::fake()->createWithContent('file.pdf', 'demo text')], false)->assertErrorCode('INVALID_FILE', 422);
        $this->change($d, 'edit', ['services' => [['mode' => 'online', 'enabled' => true, 'duration_minutes' => 7, 'fee_minor' => -1]]], false)->assertFieldErrors('services.0.duration_minutes', 'services.0.fee_minor');
        $this->getJson('/api/v1/doctors?language[]=Hindi')->assertFieldErrors('language');
        $this->change($d, 'edit', ['services' => [['mode' => 'online', 'enabled' => true, 'duration_minutes' => 15, 'fee_minor' => 0]]], false)->assertOk()->assertJsonPath('data.services.0.duration_minutes', 15)->assertJsonPath('data.services.0.fee_minor', 0);
    }

    private function seeded(): DoctorProfile
    {
        Storage::fake('local');
        $this->seed(DoctorSeeder::class);

        return DoctorProfile::where('slug', 'asha-vale')->firstOrFail();
    }

    private function sign(User $u): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($u, 'web');
    }

    private function administrator(): User
    {
        $u = User::factory()->admin()->withMfa()->create();
        $this->sign($u);

        return $u;
    }

    private function change(DoctorProfile $d, string $action, array $data = [], bool $admin = true)
    {
        return $this->postJson('/api/v1/'.($admin ? 'admin/doctors/'.$d->slug : 'doctor/profile').'/'.$action, ['version' => $d->fresh()->version, ...$data]);
    }

    public function test_directory_filters_pagination_and_public_privacy(): void
    {
        $d = $this->seeded();
        $this->getJson('/api/v1/doctors?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 5);
        $this->getJson('/api/v1/doctors?q=medicine&mode=online&language=hindi')->assertOk()->assertJsonPath('data.0.slug', $d->slug);
        $this->getJson('/api/v1/doctors/'.$d->slug)->assertOk()->assertJsonPath('data.registration_number', $d->registration_number)->assertJsonPath('data.council', $d->council)->assertJsonMissingPath('data.documents')->assertJsonMissingPath('data.email');
        $this->getJson('/api/v1/doctors/tara-reed')->assertNotFound();
        $this->get('/api/v1/doctors/tara-reed/photo')->assertNotFound();
    }

    public function test_mfa_role_and_review_separation(): void
    {
        $d = $this->seeded();
        $this->getJson('/api/v1/admin/users')->assertUnauthorized();
        $this->sign(User::factory()->admin()->create());
        $this->getJson('/api/v1/admin/users')->assertErrorCode('MFA_SETUP_REQUIRED', 403);
        foreach ([Role::Receptionist, Role::Patient] as $role) {
            $this->sign(User::factory()->withRole($role)->withMfa()->create());
            $this->getJson('/api/v1/doctor/profile')->assertForbidden();
            $this->getJson('/api/v1/admin/doctors/'.$d->slug.'/documents/'.$d->documents()->first()->id)->assertForbidden();
        }
        $u = $d->user;
        $u->assignRole(Role::Admin);
        config(['uhc.mfa.enforce' => false]);
        $this->sign($u);
        $this->change($d, 'revoke', ['reason' => 'test'])->assertErrorCode('SELF_REVIEW', 403);
    }

    public function test_transitions_uploads_and_review_workflow(): void
    {
        $this->seeded();
        $d = DoctorProfile::where('verification_status', 'draft')->firstOrFail();
        config(['uhc.mfa.enforce' => false]);
        $this->sign($d->user);
        $this->change($d, 'submit', [], false)->assertErrorCode('CREDENTIALS_INCOMPLETE', 422);
        foreach (['registration', 'qualification'] as $kind) {
            $this->change($d, 'upload', ['kind' => $kind, 'file' => UploadedFile::fake()->createWithContent('test.pdf', "%PDF-1.4\nfictional evidence\n%%EOF")], false)->assertOk();
        }
        $this->change($d, 'submit', [], false)->assertOk()->assertJsonPath('data.verification_status', 'pending_review');
        $this->change($d, 'edit', ['biography' => 'later'], false)->assertErrorCode('UNDER_REVIEW', 409);
        $admin = $this->administrator();
        $this->change($d, 'reject', ['reason' => 'Please resubmit'])->assertOk();
        $this->sign($d->user);
        $this->change($d, 'submit', [], false)->assertOk();
        $this->sign($admin);
        $this->change($d, 'verify')->assertOk();
        $this->change($d, 'publish')->assertOk();
        $this->get('/api/v1/admin/doctors/'.$d->slug.'/documents/'.$d->documents()->first()->id)->assertOk()->assertHeaderContains('Content-Disposition', 'attachment');
        $this->change($d, 'unpublish', ['reason' => 'Review'])->assertOk();
        $this->change($d, 'publish')->assertOk();
        $this->change($d, 'revoke', ['reason' => 'Evidence withdrawn'])->assertOk()->assertJsonPath('data.published', false);
        $this->sign($d->user);
        $this->change($d, 'submit', [], false)->assertOk();
        $this->sign($admin);
        $this->change($d, 'verify')->assertOk();
        $this->change($d, 'publish')->assertOk();
        $this->sign($d->user);
        $this->change($d, 'edit', ['qualifications' => 'Updated credential'], false)->assertOk()->assertJsonPath('data.verification_status', 'pending_review')->assertJsonPath('data.published', false);
        $this->getJson('/api/v1/doctors/'.$d->slug)->assertNotFound();
        $this->assertDatabaseHas('audit_logs', ['action' => 'doctor.document_download']);
    }

    public function test_slots_lead_horizon_exceptions_overlap_and_stale_version(): void
    {
        CarbonImmutable::setTestNow('2026-12-08 09:20:00 Asia/Kolkata');
        try {
            $d = $this->seeded();
            $this->administrator();
            $slots = '/api/v1/doctors/'.$d->slug.'/slots?mode=online&date=';
            $this->getJson($slots.'2026-12-08')->assertOk()->assertJsonPath('data.0.start', '2026-12-08T04:50:00+00:00');
            $this->getJson($slots.'2027-01-07')->assertOk()->assertJsonCount(0, 'data');
            $this->getJson($slots.'2027-01-06')->assertOk()->assertJsonCount(9, 'data');
            $url = '/api/v1/admin/doctors/'.$d->slug.'/schedule';
            $this->putJson($url, ['version' => 1, 'date' => '2026-12-08', 'intervals' => []])->assertOk();
            $this->getJson($slots.'2026-12-08')->assertJsonCount(0, 'data');
            $this->putJson($url, ['version' => 1, 'weekday' => 2, 'intervals' => []])->assertErrorCode('STALE_VERSION', 409);
            $i = ['starts_at' => '10:00', 'ends_at' => '11:00', 'allows_online' => true, 'allows_in_clinic' => true];
            $this->putJson($url, ['version' => 2, 'weekday' => 2, 'intervals' => [$i, $i]])->assertErrorCode('INVALID_INTERVAL', 422);
            $this->putJson($url, ['version' => 2, 'date' => '2026-12-08', 'intervals' => [$i]])->assertOk();
            $this->getJson($slots.'2026-12-08')->assertJsonCount(2, 'data');
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_services_location_guard_and_patient_admin_scope(): void
    {
        $d = $this->seeded();
        $this->administrator();
        $this->getJson('/api/v1/admin/doctors')->assertOk();
        $this->change($d, 'location', ['consultation_room_id' => null])->assertOk()->assertJsonPath('data.published', false);
        $this->change($d, 'publish')->assertErrorCode('LOCATION_REQUIRED', 409);
        $this->getJson('/api/v1/admin/patients')->assertOk();
        $this->getJson('/api/v1/admin/users')->assertOk();
    }

    public function test_invitations_resend_expiry_single_use_and_admin_guards(): void
    {
        Notification::fake();
        $admin = $this->administrator();
        $this->postJson('/api/v1/admin/doctors', ['name' => 'Demo Guest', 'email' => 'guest@uhc.example.com'])->assertCreated();
        $user = User::where('email', 'guest@uhc.example.com')->firstOrFail();
        $token = fn () => substr(Notification::sent($user, StaffInvitation::class)->last()->toMail($user)->actionUrl, -64);
        $payload = fn ($token) => ['token' => $token, 'password' => 'WelcomeDemo1', 'password_confirmation' => 'WelcomeDemo1'];
        $old = $token();
        $this->patchJson('/api/v1/admin/users/'.$user->id, ['action' => 'resend'])->assertNoContent();
        $this->postJson('/api/v1/auth/set-password', $payload($old))->assertErrorCode('INVALID_INVITATION', 422);
        $this->travel(49)->hours();
        $this->postJson('/api/v1/auth/set-password', $payload($token()))->assertErrorCode('INVALID_INVITATION', 422);
        $this->travelBack();
        $this->postJson('/api/v1/auth/set-password', $payload($token()))->assertNoContent();
        $this->postJson('/api/v1/auth/set-password', $payload($token()))->assertErrorCode('INVALID_INVITATION', 422);
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->patchJson('/api/v1/admin/users/'.$admin->id, ['action' => 'status', 'status' => 'suspended', 'reason' => 'Test'])->assertErrorCode('SELF_SUSPENSION', 409);
        $this->patchJson('/api/v1/admin/users/'.$admin->id, ['action' => 'roles', 'roles' => ['receptionist'], 'reason' => 'Test'])->assertErrorCode('LAST_ADMIN', 409);
        $this->assertTrue($admin->fresh()->isAdmin());
        $this->patchJson('/api/v1/admin/users/'.$user->id, ['action' => 'status', 'status' => 'inactive', 'reason' => 'Closed'])->assertNoContent();
        $this->patchJson('/api/v1/admin/users/'.$user->id, ['action' => 'status', 'status' => 'active', 'reason' => 'Restored'])->assertNoContent();
    }
}
