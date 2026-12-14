<?php

namespace Tests\Feature\Rentals;

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicAllocation;
use App\Models\ClinicReservation;
use App\Models\ConsultationRoom;
use App\Models\DoctorProfile;
use App\Models\User;
use App\Services\Appointments\BookAppointment;
use App\Services\Rentals\ClinicLock;
use App\Services\Rentals\ManageAllocations;
use App\Services\Rentals\ManageReservations;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real-MariaDB interleaving tests for the shared clinic lock protocol (gate G-09). A second PHP process
 * starts a competing write while THIS process holds the clinic's locks and commits its own write. The child
 * must wait, re-read after the lock, and lose cleanly with a business error. No unique index could do this:
 * overlapping periods have different start dates, and "no rows yet" has nothing to lock but the parent row.
 *
 * Real time is used (the child cannot see a frozen clock), so every date is a few days ahead.
 */
class RentalConcurrencyTest extends TestCase
{
    use BuildsRentals, DatabaseMigrations;

    private User $admin;

    private Clinic $clinic;

    private DoctorProfile $doctor;

    private string $from;

    private string $to;

    private string $slot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('uhc_testing', DB::connection()->getDatabaseName());
        config(['uhc.mfa.enforce' => false]);
        $this->doctor = $this->seedDoctors();
        $this->clinic = $this->clinic(['consultation_room_id' => $this->doctor->consultation_room_id]);
        $this->admin = User::factory()->admin()->withMfa()->create();
        $day = CarbonImmutable::now('Asia/Kolkata')->addDays(3)->startOfDay();
        while ($day->isWeekend()) {
            $day = $day->addDay();
        }
        $this->from = $day->toDateString();
        $this->to = $day->addMonths(2)->toDateString();
        $this->slot = $day->setTime(10, 0)->utc()->toIso8601String();
    }

    public function test_two_overlapping_reservations_serialize_and_exactly_one_wins(): void
    {
        [$a, $b] = [$this->enquiry(), $this->enquiry()];
        $out = $this->race(
            'app(App\Services\Rentals\ManageReservations::class)->create(App\Models\User::findOrFail(%d), %s); echo "HELD";',
            [$this->admin->id, var_export(['clinic_id' => $this->clinic->id, 'enquiry_id' => $b->id, 'starts_on' => $this->from, 'ends_on' => $this->to], true)],
            // Different start date: only the clinic lock, not an index, can stop this overlap.
            fn () => app(ManageReservations::class)->create($this->admin, ['clinic_id' => $this->clinic->id, 'enquiry_id' => $a->id, 'starts_on' => CarbonImmutable::parse($this->from)->addDays(10)->toDateString(), 'ends_on' => CarbonImmutable::parse($this->to)->addDays(10)->toDateString()]),
        );
        $this->assertStringContainsString('CLINIC_UNAVAILABLE', $out);
        $this->assertSame(1, ClinicReservation::count());
    }

    public function test_two_overlapping_allocations_serialize_and_exactly_one_wins(): void
    {
        $tenant = $this->tenant();
        $payload = $this->allocationPayload($this->clinic, $tenant, ['starts_on' => $this->from, 'ends_on' => $this->to]);
        $out = $this->race(
            'app(App\Services\Rentals\ManageAllocations::class)->create(App\Models\User::findOrFail(%d), %s); echo "ALLOCATED";',
            [$this->admin->id, var_export($payload, true)],
            fn () => app(ManageAllocations::class)->create($this->admin, array_merge($payload, ['agreement_reference' => 'WINNER-1'])),
        );
        $this->assertStringContainsString('CLINIC_UNAVAILABLE', $out);
        $this->assertSame(1, ClinicAllocation::count());
        $this->assertSame('WINNER-1', ClinicAllocation::first()->agreement_reference);
    }

    public function test_a_booking_waits_for_a_tenancy_and_then_finds_the_room_taken(): void
    {
        // This process is the rental writer (room -> clinic). The child is an in-clinic booking (doctor -> room -> clinic).
        $patient = $this->patient();
        $payload = $this->payload($this->doctor, $this->slot, 'in_clinic');
        $out = $this->race(
            'app(App\Services\Appointments\BookAppointment::class)->handle(App\Models\User::findOrFail(%d), %s); echo "BOOKED";',
            [$patient->id, var_export($payload, true)],
            fn () => app(ManageAllocations::class)->create($this->admin, $this->allocationPayload($this->clinic, $this->tenant(), ['starts_on' => $this->from, 'ends_on' => $this->to])),
        );
        $this->assertStringContainsString('SLOT_UNAVAILABLE', $out);
        $this->assertSame(0, Appointment::count());
        $this->assertSame(1, ClinicAllocation::count());
    }

    public function test_a_tenancy_waits_for_a_booking_and_then_finds_the_consultation(): void
    {
        // This process is the booking writer (doctor -> room -> clinic). The child is the tenancy writer.
        $patient = $this->patient();
        $payload = $this->payload($this->doctor, $this->slot, 'in_clinic');
        $tenantId = $this->tenant()->id;
        $alloc = $this->allocationPayload($this->clinic, \App\Models\Tenant::findOrFail($tenantId), ['starts_on' => $this->from, 'ends_on' => $this->to]);
        $out = $this->race(
            'app(App\Services\Rentals\ManageAllocations::class)->create(App\Models\User::findOrFail(%d), %s); echo "ALLOCATED";',
            [$this->admin->id, var_export($alloc, true)],
            fn () => app(BookAppointment::class)->handle($patient, $payload),
            lockDoctorFirst: true,
        );
        $this->assertStringContainsString('APPOINTMENT_CONFLICT', $out);
        $this->assertSame(1, Appointment::count());
        $this->assertSame(0, ClinicAllocation::count());
    }

    public function test_a_hold_that_expires_while_a_conversion_waits_is_not_converted(): void
    {
        $e = $this->enquiry();
        $hold = ClinicReservation::create(['clinic_id' => $this->clinic->id, 'enquiry_id' => $e->id, 'starts_on' => $this->from, 'ends_on' => $this->to,
            'expires_at' => now()->addSeconds(2), 'status' => 'active', 'actor_id' => $this->admin->id]);
        $payload = $this->allocationPayload($this->clinic, $this->tenant(), ['starts_on' => $this->from, 'ends_on' => $this->to, 'reservation_id' => $hold->id, 'enquiry_id' => $e->id]);
        $out = $this->race(
            'app(App\Services\Rentals\ManageAllocations::class)->create(App\Models\User::findOrFail(%d), %s); echo "ALLOCATED";',
            [$this->admin->id, var_export($payload, true)],
            fn () => sleep(3),    // the hold lapses while the converter is blocked on the clinic lock
        );
        $this->assertStringContainsString('RESERVATION_EXPIRED', $out);
        $this->assertSame(0, ClinicAllocation::count());
    }

    /**
     * Holds the clinic's locks in this process (room, then clinic: the shared order), starts the child, lets it block,
     * runs the competing write, and commits. Returns what the child printed.
     *
     * @param  list<mixed>  $args
     */
    private function race(string $childCode, array $args, Closure $competing, bool $lockDoctorFirst = false): string
    {
        $c = DB::connection();
        $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        if (Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'uhc_testing') exit(2);
        echo "ready\n"; flush();
        try { %s } catch (App\Exceptions\ApiException $e) { echo $e->errorCode; }
        PHP;
        $worker = new Process([PHP_BINARY, '-r', sprintf($script, vsprintf($childCode, $args))], base_path(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => $c->getName(), 'DB_DATABASE' => $c->getDatabaseName(), 'DB_HOST' => $c->getConfig('host'),
            'DB_PORT' => (string) $c->getConfig('port'), 'DB_USERNAME' => $c->getConfig('username'), 'DB_PASSWORD' => (string) $c->getConfig('password'),
        ]);
        $worker->setTimeout(40);
        try {
            $c->transaction(function () use ($worker, $competing, $lockDoctorFirst) {
                if ($lockDoctorFirst) {
                    DoctorProfile::whereKey($this->doctor->id)->lockForUpdate()->firstOrFail();
                }
                ConsultationRoom::whereKey($this->clinic->consultation_room_id)->lockForUpdate()->firstOrFail();
                ClinicLock::lockLinked($this->clinic->consultation_room_id);
                $worker->start();
                $this->assertTrue($worker->waitUntil(fn ($type, $out) => str_contains($out, 'ready')));
                usleep(400_000);   // let the child reach the lock and block on it
                $competing();
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());

            return $worker->getOutput();
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
        }
    }
}
