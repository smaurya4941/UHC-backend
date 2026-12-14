<?php

namespace Tests\Feature\Consultation;

use App\Models\DoctorProfile;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Appointments\BooksAppointments;

/** Fixtures for Phase 8 tests. Time starts at 2026-12-14 07:00 IST; the booked slot is 10:00–10:20 IST (fictional data only). */
trait ConsultsOnline
{
    use BooksAppointments;

    protected const URL = 'https://meet.google.com/abc-defg-hij';

    protected DoctorProfile $doctor;

    protected function prepare(): void
    {
        config(['uhc.mfa.enforce' => false]);
        $this->at('2026-12-14 07:00');
        $this->doctor = $this->seedDoctors();
    }

    protected function admin(): User
    {
        return User::factory()->admin()->withMfa()->create();
    }

    protected function setLink(string $ref, string $url = self::URL): TestResponse
    {
        return $this->putJson('/api/v1/appointments/'.$ref.'/meeting-link', ['url' => $url]);
    }

    protected function pay(string $ref, array $over = [], ?string $key = null): TestResponse
    {
        return $this->postJson('/api/v1/appointments/'.$ref.'/payments', array_merge(['amount_minor' => 40000, 'method' => 'cash'], $over), ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    protected function correct(int|string $id, string $kind, array $over = [], ?string $key = null): TestResponse
    {
        return $this->postJson('/api/v1/payments/'.$id.'/'.$kind, array_merge(['reason' => 'Entered in error', 'password' => 'Password@123'], $over), ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    /** Doctor starts the consultation at 10:05 IST. */
    protected function startConsultation(string $ref): void
    {
        $this->at('2026-12-14 10:05');
        $this->sign($this->doctor->user);
        $this->act($ref, 'start', ['readiness_confirmed' => true])->assertOk();
    }
}
