<?php

namespace Tests\Feature\Appointments;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET /doctors/next-slots: the "Next: …" line on public doctor cards (HANDOFF §4 Step 4). */
class NextSlotsTest extends TestCase
{
    use BooksAppointments, RefreshDatabase;

    public function test_it_returns_the_earliest_free_slot_and_skips_booked_times(): void
    {
        $doctor = $this->seedDoctors();
        $this->at('2026-12-14 08:00');

        $this->getJson('/api/v1/doctors/next-slots?slugs=asha-vale')->assertOk()
            ->assertJsonPath('data.asha-vale.start', self::MON_10)
            ->assertJsonPath('data.asha-vale.mode', 'online');

        // A pending request blocks the slot for both modes (shared doctor capacity).
        $this->booked($this->patient(), $doctor);
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/doctors/next-slots?slugs=asha-vale')->assertOk()
            ->assertJsonPath('data.asha-vale.start', self::MON_1020);
    }

    public function test_unknown_slugs_are_skipped_and_a_doctor_without_hours_gets_null(): void
    {
        $doctor = $this->seedDoctors();
        $this->at('2026-12-14 08:00');

        $data = $this->getJson('/api/v1/doctors/next-slots?slugs=asha-vale,nobody-here')->assertOk()->json('data');
        $this->assertArrayHasKey('asha-vale', $data);
        $this->assertArrayNotHasKey('nobody-here', $data);

        $doctor->weekly()->delete();
        $this->getJson('/api/v1/doctors/next-slots?slugs=asha-vale')->assertOk()->assertJsonPath('data.asha-vale', null);
    }

    public function test_slugs_are_required(): void
    {
        $this->getJson('/api/v1/doctors/next-slots')->assertFieldErrors('slugs');
    }
}
