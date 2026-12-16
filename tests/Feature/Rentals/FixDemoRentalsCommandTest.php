<?php

namespace Tests\Feature\Rentals;

use App\Models\ClinicAllocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The one-off uhc:fix-demo-rentals clean-up. */
class FixDemoRentalsCommandTest extends TestCase
{
    use BuildsRentals, RefreshDatabase;

    public function test_dry_run_changes_nothing_and_apply_frees_only_demo_data_on_doctor_rooms(): void
    {
        $doctor = $this->seedDoctors();
        $admin = User::factory()->admin()->create(['email' => 'admin@uhc.example.com']);
        $room = $this->clinic(['consultation_room_id' => $doctor->consultation_room_id]);
        $other = $this->clinic();   // not a doctor's room: never touched

        $demo = $this->tenant(true, ['email' => 'tenant1@example.com']);
        $real = $this->tenant(true, ['name' => 'Real Practice', 'phone' => '+919810000009', 'email' => 'owner@realclinic.in']);
        $today = now(config('uhc.business_timezone'))->startOfDay();
        $run = fn (string $s, string $e, $t, $c, string $ref) => ClinicAllocation::create(['clinic_id' => $c->id, 'tenant_id' => $t->id, 'starts_on' => $s, 'ends_on' => $e,
            'rent_minor' => 1, 'deposit_minor' => 1, 'inclusions' => 'x', 'agreement_reference' => $ref, 'agreement_confirmed_at' => now(), 'verified_by' => $admin->id, 'actor_id' => $admin->id, 'status' => 'active']);
        $mine = $run($today->subMonth()->toDateString(), $today->addMonths(3)->toDateString(), $demo, $room, 'UHC-DEMO-AGR-001');
        $kept = $run($today->subMonth()->toDateString(), $today->addMonths(3)->toDateString(), $real, $this->clinic(['consultation_room_id' => \App\Models\DoctorProfile::where('slug', 'mira-cedar')->value('consultation_room_id')]), 'REAL-1');
        $elsewhere = $run($today->subMonth()->toDateString(), $today->addMonths(3)->toDateString(), $demo, $other, 'UHC-DEMO-AGR-002');

        $this->artisan('uhc:fix-demo-rentals')->assertSuccessful();
        $this->assertSame('active', $mine->fresh()->status->value);

        $this->artisan('uhc:fix-demo-rentals', ['--apply' => true])->assertSuccessful();
        $this->assertSame('terminated', $mine->fresh()->status->value);
        $this->assertSame('active', $elsewhere->fresh()->status->value);
        $this->assertDatabaseHas('audit_logs', ['action' => 'allocation.terminated', 'entity_id' => (string) $mine->id, 'actor_id' => $admin->id]);

        // Running it again finds nothing more to do.
        $this->artisan('uhc:fix-demo-rentals', ['--apply' => true])->expectsOutputToContain('Changed 0')->assertSuccessful();
        $this->assertSame('active', $kept->fresh()->status->value);   // real data is only reported
    }

    public function test_it_refuses_a_missing_or_non_admin_actor(): void
    {
        User::factory()->create(['email' => 'patient@uhc.example.com']);
        $this->artisan('uhc:fix-demo-rentals')->assertFailed();
        $this->artisan('uhc:fix-demo-rentals', ['--actor' => 'patient@uhc.example.com'])->assertFailed();
    }
}
