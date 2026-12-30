<?php

namespace Tests\Feature\Appointments;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET /doctors?date=&time=: the home banner search lists only doctors with a free slot then. */
class DirectoryAvailabilityTest extends TestCase
{
    use BooksAppointments, RefreshDatabase;

    public function test_a_date_lists_only_doctors_who_are_free_with_the_first_matching_slot(): void
    {
        $doctor = $this->seedDoctors();
        $this->at('2026-12-14 08:00');

        $this->assertSame(['start' => self::MON_10, 'mode' => 'online'], $this->slotOf('date=2026-12-14'));
        $this->assertSame(['start' => self::MON_10, 'mode' => 'in_clinic'], $this->slotOf('date=2026-12-14&mode=in_clinic'));

        // A booked time is skipped, and a doctor without hours that weekday is left out.
        $this->booked($this->patient(), $doctor);
        $this->app['auth']->forgetGuards();
        $this->assertSame(self::MON_1020, $this->slotOf('date=2026-12-14')['start']);

        $doctor->weekly()->where('weekday', 1)->delete();
        $this->assertNull($this->slotOf('date=2026-12-14'));
        $this->assertNotNull($this->slotOf('date=2026-12-15'));
    }

    public function test_time_of_day_narrows_the_date_and_the_total_matches(): void
    {
        $doctor = $this->seedDoctors();
        $this->at('2026-12-14 08:00');
        $doctor->weekly()->where('weekday', 1)->update(['starts_at' => '17:00:00', 'ends_at' => '18:00:00']);

        $this->assertNull($this->slotOf('date=2026-12-14&time=morning'));
        $this->assertNull($this->slotOf('date=2026-12-14&time=afternoon'));
        $this->assertSame('2026-12-14T11:30:00+00:00', $this->slotOf('date=2026-12-14&time=evening')['start']);

        $this->getJson('/api/v1/doctors?date=2026-12-14&time=evening')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/doctors?date=2026-12-13')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_without_a_date_nothing_changes_and_bad_input_is_refused(): void
    {
        $this->seedDoctors();
        $this->at('2026-12-14 08:00');

        $this->assertArrayNotHasKey('matched_slot', $this->getJson('/api/v1/doctors')->assertOk()->json('data.0'));
        $this->getJson('/api/v1/doctors?time=morning')->assertFieldErrors('date');
        $this->getJson('/api/v1/doctors?date=tomorrow')->assertFieldErrors('date');
        $this->getJson('/api/v1/doctors?date=2026-12-14&time=noon')->assertFieldErrors('time');
    }

    /** @return array{start: string, mode: string}|null asha-vale's matched slot, or null when she is not listed */
    private function slotOf(string $query): ?array
    {
        $rows = $this->getJson('/api/v1/doctors?per_page=50&'.$query)->assertOk()->json('data');

        return collect($rows)->firstWhere('slug', 'asha-vale')['matched_slot'] ?? null;
    }
}
