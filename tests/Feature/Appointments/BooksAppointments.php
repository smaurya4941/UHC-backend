<?php

namespace Tests\Feature\Appointments;

use App\Models\DoctorProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DoctorSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Shared fixtures for Phase 7 tests. The seeded doctor "asha-vale" works Mon–Fri
 * 10:00–13:00 IST, 20-minute slots, online ₹400 / in-clinic ₹500.
 * Monday 2026-12-14 10:00 IST = 2026-12-14T04:30:00Z.
 */
trait BooksAppointments
{
    protected const MON_10 = '2026-12-14T04:30:00+00:00';

    protected const MON_1020 = '2026-12-14T04:50:00+00:00';

    protected const MON_11 = '2026-12-14T05:30:00+00:00';

    protected const MON_1120 = '2026-12-14T05:50:00+00:00';

    protected function seedDoctors(): DoctorProfile
    {
        Storage::fake('local');
        $this->seed(DoctorSeeder::class);

        return DoctorProfile::where('slug', 'asha-vale')->firstOrFail();
    }

    protected function at(string $localTime): void
    {
        $this->travelTo(CarbonImmutable::parse($localTime, 'Asia/Kolkata'));
    }

    protected function sign(User $u): User
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($u, 'web');

        return $u;
    }

    protected function patient(): User
    {
        return User::factory()->patient()->create();
    }

    protected function receptionist(): User
    {
        return User::factory()->receptionist()->withMfa()->create();
    }

    /** @return array<string, mixed> */
    protected function payload(DoctorProfile $d, string $start = self::MON_10, string $mode = 'online', array $extra = []): array
    {
        $service = $d->services()->where('mode', $mode)->firstOrFail();

        return ['doctor_id' => (string) $d->id, 'mode' => $mode, 'starts_at' => $start,
            'quoted_fee_minor' => (int) $service->fee_minor, 'quoted_duration_minutes' => (int) $service->duration_minutes,
            'consent' => true, 'consent_version' => 'v1', ...$extra];
    }

    protected function book(array $payload, ?string $key = null): TestResponse
    {
        return $this->postJson('/api/v1/appointments', $payload, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    protected function act(string $reference, string $action, array $data = []): TestResponse
    {
        return $this->postJson('/api/v1/appointments/'.$reference.'/'.$action, $data, ['Idempotency-Key' => (string) Str::uuid()]);
    }

    /** Signs in as $patient and books; returns the reference. */
    protected function booked(User $patient, DoctorProfile $d, string $start = self::MON_10, string $mode = 'online', array $extra = []): string
    {
        $this->sign($patient);

        return $this->book($this->payload($d, $start, $mode, $extra))->assertCreated()->json('data.reference');
    }

    /** Books and confirms as the doctor; returns the reference. */
    protected function confirmed(User $patient, DoctorProfile $d, string $start = self::MON_10, string $mode = 'online'): string
    {
        $ref = $this->booked($patient, $d, $start, $mode);
        $this->sign($d->user);
        $this->act($ref, 'confirm')->assertOk()->assertJsonPath('data.status', 'confirmed');

        return $ref;
    }

    /** @return list<string> slot start times (UTC ISO) for Monday 2026-12-14 */
    protected function slotStarts(DoctorProfile $d, string $mode = 'online'): array
    {
        return array_column($this->getJson('/api/v1/doctors/'.$d->slug.'/slots?date=2026-12-14&mode='.$mode)->assertOk()->json('data'), 'start');
    }
}
