<?php

namespace Tests\Feature\Rentals;

use App\Models\Clinic;
use App\Models\ClinicAllocation;
use App\Models\ClinicReservation;
use App\Models\User;
use App\Services\Rentals\ClinicConflicts;
use Database\Seeders\DemoUserSeeder;
use Database\Seeders\DoctorSeeder;
use Database\Seeders\RentalSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Scheduled tasks, occupancy and the demo seeder. */
class HousekeepingTest extends TestCase
{
    use BuildsRentals, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-12-14 07:00');
    }

    private function allocation(array $over = []): ClinicAllocation
    {
        $actor = User::factory()->admin()->withMfa()->create();

        return ClinicAllocation::create(array_merge([
            'clinic_id' => $this->clinic()->id, 'tenant_id' => $this->tenant()->id, 'starts_on' => '2026-12-14', 'ends_on' => '2027-03-14', 'rent_minor' => 1, 'deposit_minor' => 0,
            'inclusions' => 'x', 'agreement_reference' => 'A-'.random_int(1, 9999), 'agreement_confirmed_at' => now(), 'verified_by' => $actor->id, 'actor_id' => $actor->id, 'status' => 'scheduled',
        ], $over));
    }

    public function test_status_is_date_aware_before_any_scheduler_runs(): void
    {
        $a = $this->allocation(['status' => 'scheduled', 'starts_on' => '2026-12-14']);
        $this->assertSame('active', $a->effectiveStatus('2026-12-14')->value);
        $this->assertSame('scheduled', $a->effectiveStatus('2026-12-13')->value);
        $this->assertSame('ended', $a->effectiveStatus('2027-03-14')->value);            // the exclusive end day is already free
        $this->assertSame('active', $a->effectiveStatus('2027-03-13')->value);
    }

    public function test_reconcile_and_expiry_commands_are_idempotent(): void
    {
        $started = $this->allocation(['status' => 'scheduled', 'starts_on' => '2026-12-14']);
        $over = $this->allocation(['status' => 'active', 'starts_on' => '2026-10-01', 'ends_on' => '2026-12-14']);
        $future = $this->allocation(['status' => 'scheduled', 'starts_on' => '2027-02-01', 'ends_on' => '2027-05-01']);
        $admin = User::factory()->admin()->withMfa()->create();
        $hold = ClinicReservation::create(['clinic_id' => $future->clinic_id, 'enquiry_id' => $this->enquiry()->id, 'starts_on' => '2027-06-01', 'ends_on' => '2027-07-01',
            'expires_at' => now()->subMinute(), 'status' => 'active', 'actor_id' => $admin->id]);

        $this->artisan('uhc:reconcile-clinic-allocations')->expectsOutputToContain('Activated 1, ended 1')->assertSuccessful();
        $this->artisan('uhc:reconcile-clinic-allocations')->expectsOutputToContain('Activated 0, ended 0')->assertSuccessful();
        $this->assertSame(['active', 'ended', 'scheduled'], [$started->fresh()->status->value, $over->fresh()->status->value, $future->fresh()->status->value]);

        $this->artisan('uhc:expire-clinic-reservations')->expectsOutputToContain('Expired 1')->assertSuccessful();
        $this->artisan('uhc:expire-clinic-reservations')->expectsOutputToContain('Expired 0')->assertSuccessful();
        $this->assertSame('expired', $hold->fresh()->status->value);
        $this->assertDatabaseHas('audit_logs', ['action' => 'reservation.expired', 'entity_id' => (string) $hold->id]);
    }

    public function test_reminders_are_queued_once(): void
    {
        $admin = User::factory()->admin()->withMfa()->create();
        $this->allocation(['status' => 'active', 'starts_on' => '2026-10-01', 'ends_on' => '2027-01-13']);   // 30 days from 2026-12-14
        $staff = User::count();                                                  // every admin (fixtures create several) gets one
        $this->artisan('uhc:notify-rental-expiries')->expectsOutputToContain("Queued $staff")->assertSuccessful();
        $this->artisan('uhc:notify-rental-expiries')->expectsOutputToContain('Queued 0')->assertSuccessful();
        $this->assertDatabaseHas('notification_intents', ['event' => 'rental.expiring_30d', 'recipient_id' => $admin->id]);
    }

    public function test_occupancy_counts_a_tenancy_in_a_room_under_maintenance(): void
    {
        $this->admin();
        $a = $this->allocation(['status' => 'active', 'starts_on' => '2026-12-01']);
        $this->clinic();
        $a->clinic->update(['operational_status' => 'maintenance']);
        $r = $this->getJson('/api/v1/admin/clinics/occupancy')->assertOk()->json('data');
        $this->assertSame(2, $r['total_clinics']);
        $this->assertSame(1, $r['by_status']['maintenance']);
        $this->assertSame(1, $r['by_status']['available']);
        $this->assertSame(1, $r['clinics_with_tenancy']);                       // contractual occupancy is unchanged by the repair
        $this->assertEquals(50, $r['occupancy_rate_percent']);
    }

    public function test_the_demo_seeder_builds_a_consistent_property(): void
    {
        Storage::fake('local');
        $this->seed([DemoUserSeeder::class, DoctorSeeder::class, RentalSeeder::class]);
        $this->assertSame(20, Clinic::count());
        $this->assertSame(8, \App\Models\Tenant::count());
        $this->assertGreaterThan(0, \App\Models\RentalEnquiry::count());

        $conflicts = app(ClinicConflicts::class);
        foreach (Clinic::with('building')->get() as $clinic) {
            // Seeded commitments never overlap each other: each clinic's blocking rows are pairwise disjoint.
            $rows = $conflicts->commitments($clinic->id, '2000-01-01', '2100-01-01')->all();
            foreach ($rows as $i => $x) {
                foreach (array_slice($rows, $i + 1) as $y) {
                    $this->assertFalse($x['starts_on'] < $y['ends_on'] && $x['ends_on'] > $y['starts_on'] && $x['type'] !== 'block' && $y['type'] !== 'block', "overlap in clinic {$clinic->room_number}");
                }
            }
        }
        // The demo doctors' consultation rooms carry no rental commitment, or their in-clinic slots would vanish.
        foreach (Clinic::whereNotNull('consultation_room_id')->get() as $clinic) {
            $busy = $conflicts->roomBusyRanges($clinic->consultation_room_id, now()->startOfDay(), now()->addDays(120));
            $this->assertCount(0, $busy, "clinic {$clinic->room_number} blocks a demo doctor's room");
        }
        $this->getJson('/api/v1/clinics')->assertOk()->assertJsonStructure(['data' => [['slug', 'availability']], 'meta' => ['total']]);
        $this->assertSame(20, DB::table('clinics')->count());
        // Re-running changes nothing.
        $this->seed(RentalSeeder::class);
        $this->assertSame(20, Clinic::count());
    }
}
