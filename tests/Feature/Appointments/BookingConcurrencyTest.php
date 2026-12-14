<?php

namespace Tests\Feature\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Services\Appointments\BookAppointment;
use App\Services\Appointments\ChangeAppointment;
use App\Services\Appointments\ManageReschedules;
use App\Support\Idempotency;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real-MariaDB interleaving tests (FT-010…014, gate G-07). A second PHP process tries a write
 * while this process holds the doctor row lock and commits a competing write. The second
 * process must wait for the lock, re-read, and lose cleanly with a business error.
 *
 * Uses real time (another process cannot see a frozen clock), so slots are a few days ahead.
 */
class BookingConcurrencyTest extends TestCase
{
    use BooksAppointments, DatabaseMigrations;

    private DoctorProfile $doctor;

    private string $slot;

    private string $nextSlot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('uhc_testing', DB::connection()->getDatabaseName());
        $this->doctor = $this->seedDoctors();
        $day = CarbonImmutable::now('Asia/Kolkata')->addDays(3)->startOfDay();
        while ($day->isWeekend()) {
            $day = $day->addDay();
        }
        $this->slot = $day->setTime(10, 0)->utc()->toIso8601String();
        $this->nextSlot = $day->setTime(10, 20)->utc()->toIso8601String();
    }

    public function test_two_bookings_for_one_slot_serialize_and_one_wins(): void
    {
        [$first, $second] = [$this->patient(), $this->patient()];
        $output = $this->race(
            'app(App\Services\Appointments\BookAppointment::class)->handle(App\Models\User::findOrFail(%d), %s); echo "BOOKED";',
            [$second->id, var_export($this->payload($this->doctor, $this->slot), true)],
            fn () => app(BookAppointment::class)->handle($first, $this->payload($this->doctor, $this->slot)),
        );

        $this->assertStringContainsString('SLOT_UNAVAILABLE', $output);
        $this->assertSame(1, Appointment::count());
        $this->assertSame($first->patientProfile->id, Appointment::first()->patient_id);
    }

    public function test_confirm_waits_for_a_concurrent_cancel_and_then_fails(): void
    {
        $patient = $this->patient();
        $a = app(BookAppointment::class)->handle($patient, $this->payload($this->doctor, $this->slot));
        $output = $this->race(
            '$a=App\Models\Appointment::findOrFail(%d); app(App\Services\Appointments\ChangeAppointment::class)->run($a->doctor->user, $a, "confirm"); echo "CONFIRMED";',
            [$a->id],
            fn () => app(ChangeAppointment::class)->run($patient, $a, 'cancel'),
        );

        $this->assertStringContainsString('INVALID_TRANSITION', $output);
        $this->assertSame(AppointmentStatus::Cancelled, $a->fresh()->status);
    }

    public function test_confirm_rechecks_expiry_under_the_lock(): void
    {
        $a = app(BookAppointment::class)->handle($this->patient(), $this->payload($this->doctor, $this->slot));
        $output = $this->race(
            '$a=App\Models\Appointment::findOrFail(%d); app(App\Services\Appointments\ChangeAppointment::class)->run($a->doctor->user, $a, "confirm"); echo "CONFIRMED";',
            [$a->id],
            // While the confirmation waits, the hold runs out (as if time passed).
            fn () => Appointment::whereKey($a->id)->update(['expires_at' => now()->subSecond()]),
        );

        $this->assertStringContainsString('BOOKING_EXPIRED', $output);
        $this->assertSame(AppointmentStatus::PendingConfirmation, $a->fresh()->status);
    }

    public function test_reschedule_approval_loses_to_a_booking_of_the_target(): void
    {
        $patient = $this->patient();
        $a = app(BookAppointment::class)->handle($patient, $this->payload($this->doctor, $this->slot));
        app(ChangeAppointment::class)->run($this->doctor->user, $a, 'confirm');
        $request = app(ManageReschedules::class)->request($patient, $a->fresh(), ['target_starts_at' => $this->nextSlot]);
        $output = $this->race(
            '$r=App\Models\RescheduleRequest::findOrFail(%d); app(App\Services\Appointments\ManageReschedules::class)->resolve($r->appointment->doctor->user, $r, "approve"); echo "APPROVED";',
            [$request->id],
            fn () => app(BookAppointment::class)->handle($this->patient(), $this->payload($this->doctor, $this->nextSlot)),
        );

        $this->assertStringContainsString('SLOT_UNAVAILABLE', $output);
        $this->assertSame($this->slot, $a->fresh()->starts_at->toIso8601String(), 'the original appointment is untouched');
        $this->assertSame('pending', $request->fresh()->status->value);
    }

    public function test_a_concurrent_retry_with_the_same_key_replays_the_first_result(): void
    {
        $patient = $this->patient();
        $payload = $this->payload($this->doctor, $this->slot);
        $book = fn () => app(Idempotency::class)->run($patient, 'same-key-0001', 'appointments.create', $payload,
            fn () => app(BookAppointment::class)->handle($patient, $payload),
            fn (string $ref) => Appointment::where('reference', $ref)->firstOrFail());
        $output = $this->race(
            '$u=App\Models\User::findOrFail(%d); $p=%s; [$a]=app(App\Support\Idempotency::class)->run($u,"same-key-0001","appointments.create",$p,fn()=>app(App\Services\Appointments\BookAppointment::class)->handle($u,$p),fn($ref)=>App\Models\Appointment::where("reference",$ref)->firstOrFail()); echo "REF:".$a->reference;',
            [$patient->id, var_export($payload, true)],
            $book,
        );

        $this->assertSame(1, Appointment::count());
        $this->assertStringContainsString('REF:'.Appointment::first()->reference, $output);
    }

    /**
     * Starts $childCode (sprintf'd with $args) in a second process while this process holds the
     * doctor row lock; then runs $competing and commits. Returns the child's output, which is
     * the ApiException code when the child loses.
     */
    private function race(string $childCode, array $args, Closure $competing): string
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
        $worker->setTimeout(30);
        try {
            $c->transaction(function () use ($worker, $competing) {
                DoctorProfile::whereKey($this->doctor->id)->lockForUpdate()->firstOrFail();
                $worker->start();
                $this->assertTrue($worker->waitUntil(fn ($type, $out) => str_contains($out, 'ready')));
                usleep(300_000);   // let the child reach the lock and block on it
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
