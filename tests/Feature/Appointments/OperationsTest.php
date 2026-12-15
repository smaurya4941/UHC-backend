<?php

namespace Tests\Feature\Appointments;

use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\RescheduleRequest;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Phase 7: reception, consultation flow, no-show, reschedules and schedule commitments. */
class OperationsTest extends TestCase
{
    use BooksAppointments, RefreshDatabase;

    private DoctorProfile $doctor;

    protected function setUp(): void
    {
        parent::setUp();
        config(['uhc.mfa.enforce' => false]);
        $this->at('2026-12-14 07:00');
        $this->doctor = $this->seedDoctors();
    }

    public function test_reception_creates_assisted_patient_and_books_and_confirms(): void
    {
        $desk = $this->sign($this->receptionist());
        $new = ['full_name' => 'Demo Walk In', 'phone' => '98765 43210', 'adult_confirmed' => true];
        $this->postJson('/api/v1/patients', [...$new, 'adult_confirmed' => false])->assertFieldErrors('adult_confirmed');
        $this->postJson('/api/v1/patients', [...$new, 'date_of_birth' => '2015-01-01'])->assertFieldErrors('date_of_birth');
        $id = $this->postJson('/api/v1/patients', $new)->assertCreated()->assertJsonPath('data.assisted', true)
            ->assertJsonPath('data.phone', '+91 ••••• •3210')->json('data.id');
        $this->postJson('/api/v1/patients', $new)->assertErrorCode('POSSIBLE_DUPLICATE', 409)->assertJsonPath('error.details.matches.0.id', $id);
        $this->postJson('/api/v1/patients', [...$new, 'confirm_new' => true])->assertCreated();
        $this->getJson('/api/v1/patients?q=43210')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/patients?q=walk')->assertOk()->assertJsonPath('data.0.name', 'Demo Walk In');
        $this->assertDatabaseHas('consents', ['patient_profile_id' => $id, 'purpose' => 'adult_declaration', 'actor_id' => $desk->id]);

        $res = $this->book($this->payload($this->doctor, mode: 'in_clinic', extra: ['patient_id' => $id, 'confirm' => true]))->assertCreated()
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.source', 'reception')
            ->assertJsonPath('data.fee_minor', 50000)->assertJsonPath('data.location', 'Demo Room C-200, UHC, Floor 2')
            ->assertJsonPath('data.patient.phone', '+919876543210');
        $a = Appointment::where('reference', $res->json('data.reference'))->firstOrFail();
        $this->assertSame(['created', 'confirmed'], $a->history()->orderBy('id')->pluck('event')->all());
        $this->assertDatabaseHas('consents', ['patient_profile_id' => $id, 'purpose' => 'booking_terms', 'actor_id' => $desk->id, 'user_id' => null]);
        // No login for an assisted patient, so only the doctor is notified.
        $this->assertSame([$this->doctor->user_id], DB::table('notification_intents')->where('appointment_id', $a->id)->distinct()->pluck('recipient_id')->all());

        // Patients cannot search the patient register.
        $this->sign($this->patient());
        $this->getJson('/api/v1/patients?q=walk')->assertForbidden();
        $this->postJson('/api/v1/patients', $new)->assertForbidden();
    }

    public function test_online_visits_have_no_check_in(): void
    {
        $ref = $this->confirmed($this->patient(), $this->doctor);
        $this->at('2026-12-14 09:30');
        $this->sign($this->receptionist());
        $this->act($ref, 'check-in')->assertErrorCode('NOT_IN_CLINIC', 409);
        $this->sign($this->doctor->user);
        $actions = $this->getJson('/api/v1/appointments/'.$ref)->assertOk()->json('data.allowed_actions');
        $this->assertNotContains('check_in', $actions);
    }

    public function test_in_clinic_consultation_needs_check_in_and_only_the_doctor_runs_it(): void
    {
        $ref = $this->confirmed($this->patient(), $this->doctor, mode: 'in_clinic');
        $desk = $this->receptionist();

        $this->sign($desk);
        $this->at('2026-12-13 12:00');
        $this->act($ref, 'check-in')->assertErrorCode('CHECK_IN_NOT_OPEN', 409);
        $this->at('2026-12-14 09:50');
        $this->sign($this->doctor->user);
        $this->act($ref, 'start', ['readiness_confirmed' => true])->assertErrorCode('CHECK_IN_REQUIRED', 409);
        $this->sign($desk);
        $this->act($ref, 'check-in')->assertOk()->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.checked_in_at', now()->toIso8601String());
        $this->act($ref, 'check-in')->assertErrorCode('ALREADY_CHECKED_IN', 409);
        $this->act($ref, 'start', ['readiness_confirmed' => true])->assertErrorCode('FORBIDDEN', 403);

        $this->sign($this->doctor->user);
        $this->act($ref, 'start')->assertFieldErrors('readiness_confirmed');
        $this->act($ref, 'start', ['readiness_confirmed' => true])->assertOk()->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.allowed_actions', ['cancel', 'complete', 'upload_prescription']);
        $this->sign($desk);
        $this->act($ref, 'complete')->assertErrorCode('FORBIDDEN', 403);
        $this->act($ref, 'cancel', ['reason' => 'x'])->assertErrorCode('INVALID_TRANSITION', 409);
        $this->sign($this->doctor->user);
        $this->act($ref, 'complete')->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.allowed_actions', ['upload_prescription']);
        $this->getJson('/api/v1/appointments/'.$ref.'/history')->assertJsonCount(5, 'data')->assertJsonPath('data.2.actor', 'clinic');
    }

    public function test_online_start_records_attendance_one_consultation_at_a_time_and_no_show_grace(): void
    {
        $first = $this->confirmed($this->patient(), $this->doctor);
        $second = $this->confirmed($this->patient(), $this->doctor, self::MON_1020);
        $third = $this->confirmed($this->patient(), $this->doctor, self::MON_11);

        $this->sign($this->doctor->user);
        $this->at('2026-12-14 09:40');
        $this->act($first, 'start', ['readiness_confirmed' => true])->assertErrorCode('TOO_EARLY', 409);
        $this->at('2026-12-14 10:10');
        $this->act($first, 'no-show', ['reason' => 'Not joined'])->assertErrorCode('NO_SHOW_TOO_EARLY', 409);
        $this->act($first, 'start', ['readiness_confirmed' => true])->assertOk()->assertJsonPath('data.checked_in_at', now()->toIso8601String());
        // FR-APT-022: never two running consultations for one doctor, even during an overrun.
        $this->act($second, 'start', ['readiness_confirmed' => true])->assertErrorCode('CONSULTATION_IN_PROGRESS', 409);
        $this->act($first, 'complete')->assertOk();
        $this->act($second, 'start', ['readiness_confirmed' => true])->assertOk();

        $this->at('2026-12-14 11:15');
        $this->sign($this->receptionist());
        $this->act($third, 'no-show')->assertFieldErrors('reason');
        $this->act($third, 'no-show', ['reason' => 'Did not join the call'])->assertOk()->assertJsonPath('data.status', 'no_show');
    }

    public function test_reschedule_keeps_the_original_until_an_atomic_approved_swap(): void
    {
        $patient = $this->patient();
        $ref = $this->confirmed($patient, $this->doctor);
        $url = '/api/v1/appointments/'.$ref.'/reschedules';
        $request = fn (string $target) => $this->postJson($url, ['target_starts_at' => $target, 'reason' => 'Clash with work'], ['Idempotency-Key' => (string) Str::uuid()]);
        $resolve = fn (string $id, string $action, array $data = []) => $this->postJson('/api/v1/reschedules/'.$id.'/'.$action, $data, ['Idempotency-Key' => (string) Str::uuid()]);

        $this->sign($patient);
        $request(self::MON_10)->assertFieldErrors('target_starts_at');
        $first = $request(self::MON_11)->assertCreated()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.appointment.starts_at', self::MON_10)->assertJsonPath('data.allowed_actions', ['withdraw'])
            ->assertJsonPath('data.expires_at', self::MON_10)->json('data.id');
        $request(self::MON_1120)->assertErrorCode('RESCHEDULE_PENDING', 409);
        // The target is not held; the original still is.
        $this->assertContains(self::MON_11, $this->slotStarts($this->doctor));
        $this->assertNotContains(self::MON_10, $this->slotStarts($this->doctor));

        // Someone else takes the target: approval fails and nothing changes.
        $this->booked($this->patient(), $this->doctor, self::MON_11);
        $this->sign($this->doctor->user);
        $this->getJson('/api/v1/reschedules?status=pending')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.allowed_actions', ['approve', 'reject']);
        $resolve($first, 'approve')->assertErrorCode('SLOT_UNAVAILABLE', 409);
        $this->assertSame(self::MON_10, Appointment::where('reference', $ref)->value('starts_at')->toIso8601String());
        $resolve($first, 'reject')->assertFieldErrors('reason');
        $resolve($first, 'reject', ['reason' => 'Target taken'])->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->sign($patient);
        $second = $request(self::MON_1120)->assertCreated()->json('data.id');
        $this->sign($this->receptionist());
        $resolve($second, 'approve')->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.appointment.starts_at', self::MON_1120)->assertJsonPath('data.appointment.reschedule_count', 1)
            ->assertJsonPath('data.appointment.reference', $ref);
        $this->assertContains(self::MON_10, $this->slotStarts($this->doctor), 'the old slot is released');
        $this->assertDatabaseHas('appointment_history', ['event' => 'rescheduled', 'old_starts_at' => '2026-12-14 04:30:00', 'new_starts_at' => '2026-12-14 05:50:00']);

        Settings::set('booking.max_reschedules', 1);
        $this->sign($patient);
        $request(self::MON_10)->assertErrorCode('RESCHEDULE_LIMIT', 409);
        $this->sign(User::factory()->patient()->create());
        $request(self::MON_10)->assertErrorCode('NOT_FOUND', 404);
    }

    public function test_withdraw_cancel_closes_requests_and_cutoff_applies(): void
    {
        $patient = $this->patient();
        $ref = $this->confirmed($patient, $this->doctor, self::MON_11);
        $this->sign($patient);
        $id = $this->postJson('/api/v1/appointments/'.$ref.'/reschedules', ['target_starts_at' => self::MON_1120], ['Idempotency-Key' => 'reschedule-0001'])->assertCreated()->json('data.id');
        $this->act($ref, 'cancel')->assertOk();
        $this->assertSame('withdrawn', RescheduleRequest::findOrFail($id)->status->value);

        $other = $this->confirmed($patient, $this->doctor, self::MON_1020);
        $this->at('2026-12-14 08:30');   // 1h50m before: inside the 2-hour cutoff for patients
        $this->sign($patient);
        $this->postJson('/api/v1/appointments/'.$other.'/reschedules', ['target_starts_at' => self::MON_1120], ['Idempotency-Key' => 'reschedule-0002'])->assertErrorCode('RESCHEDULE_CUTOFF', 409);
    }

    public function test_pending_marker_allows_one_pending_request_per_appointment(): void
    {
        $ref = $this->confirmed($this->patient(), $this->doctor);
        $a = Appointment::where('reference', $ref)->firstOrFail();
        $row = ['requested_by' => $a->created_by, 'target_starts_at' => '2026-12-14 05:30:00', 'target_ends_at' => '2026-12-14 05:50:00', 'expires_at' => '2026-12-14 04:30:00'];
        $a->rescheduleRequests()->create([...$row, 'status' => 'rejected']);
        $a->rescheduleRequests()->create([...$row, 'status' => 'rejected']);
        $a->rescheduleRequests()->create([...$row, 'status' => 'pending']);
        $this->expectException(UniqueConstraintViolationException::class);
        $a->rescheduleRequests()->create([...$row, 'status' => 'pending']);
    }

    public function test_schedule_changes_cannot_strand_bookings_and_unpublishing_builds_a_review_list(): void
    {
        $ref = $this->booked($this->patient(), $this->doctor);
        $this->sign($this->doctor->user);
        $version = fn () => $this->doctor->fresh()->version;

        $this->putJson('/api/v1/doctor/schedule', ['version' => $version(), 'date' => '2026-12-14', 'intervals' => []])
            ->assertErrorCode('SCHEDULE_CONFLICT', 409)->assertJsonPath('error.details.conflicts.0.reference', $ref);
        $this->putJson('/api/v1/doctor/schedule', ['version' => $version(), 'weekday' => 1, 'intervals' => [['starts_at' => '11:00', 'ends_at' => '13:00', 'allows_online' => true, 'allows_in_clinic' => true]]])
            ->assertErrorCode('SCHEDULE_CONFLICT', 409);
        $this->putJson('/api/v1/doctor/schedule', ['version' => $version(), 'weekday' => 1, 'intervals' => [['starts_at' => '10:00', 'ends_at' => '13:00', 'allows_online' => false, 'allows_in_clinic' => true]]])
            ->assertErrorCode('SCHEDULE_CONFLICT', 409);
        // Changes that keep the booking inside working hours are fine.
        $this->putJson('/api/v1/doctor/schedule', ['version' => $version(), 'weekday' => 1, 'intervals' => [['starts_at' => '09:00', 'ends_at' => '10:20', 'allows_online' => true, 'allows_in_clinic' => false]]])->assertOk();
        $this->getJson('/api/v1/doctor/profile')->assertJsonPath('review_list', null)->assertJsonPath('data.review_list', []);

        $admin = $this->sign(User::factory()->admin()->withMfa()->create());
        $this->postJson('/api/v1/admin/doctors/'.$this->doctor->slug.'/unpublish', ['version' => $version(), 'reason' => 'Leave'])->assertOk()
            ->assertJsonPath('data.review_list.0.reference', $ref)->assertJsonPath('data.review_list.0.status', 'pending_confirmation');
        $this->assertNotNull($admin);
        $this->assertSame('pending_confirmation', Appointment::where('reference', $ref)->value('status')->value, 'nothing is cancelled automatically');
    }
}
