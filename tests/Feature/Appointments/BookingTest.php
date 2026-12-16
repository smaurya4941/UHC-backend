<?php

namespace Tests\Feature\Appointments;

use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 7: self-booking, quotes, idempotency, expiry, cancellation and privacy. */
class BookingTest extends TestCase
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

    public function test_patient_id_filter_never_shows_another_doctors_visits(): void
    {
        $patient = $this->patient();
        $mine = $this->booked($patient, $this->doctor, self::MON_10);
        $other = DoctorProfile::where('slug', 'mira-cedar')->firstOrFail();
        $this->booked($patient, $other, self::MON_11);
        $patientId = $this->getJson('/api/v1/appointments/'.$mine)->assertOk()->json('data.patient.id');

        $this->sign($this->doctor->user);
        $this->getJson('/api/v1/appointments?as=doctor&patient_id='.$patientId)->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.reference', $mine);
        $this->getJson('/api/v1/appointments?as=doctor&patient_id=999999')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/appointments?as=doctor&patient_id=abc')->assertFieldErrors('patient_id');
    }

    public function test_patient_books_a_pending_appointment_with_snapshots_consent_and_history(): void
    {
        $patient = $this->sign($this->patient());
        $this->assertContains(self::MON_10, $this->slotStarts($this->doctor));

        $res = $this->book($this->payload($this->doctor, extra: ['reason_for_visit' => 'Recurring headache']))->assertCreated()
            ->assertJsonPath('data.status', 'pending_confirmation')
            ->assertJsonPath('data.fee_minor', 40000)
            ->assertJsonPath('data.duration_minutes', 20)
            ->assertJsonPath('data.starts_at', self::MON_10)
            ->assertJsonPath('data.ends_at', self::MON_1020)
            ->assertJsonPath('data.source', 'patient')
            // min(created + 2h, start) = 09:00 IST
            ->assertJsonPath('data.expires_at', '2026-12-14T03:30:00+00:00')
            ->assertJsonPath('data.reason_for_visit', 'Recurring headache')
            ->assertJsonPath('data.allowed_actions', ['cancel']);
        $ref = $res->json('data.reference');
        $this->assertMatchesRegularExpression('/^UHC-[2-9A-HJ-NP-Z]{6}$/', $ref);

        $row = Appointment::where('reference', $ref)->firstOrFail();
        $this->assertNotSame('Recurring headache', $row->getRawOriginal('reason_for_visit'), 'reason for visit is encrypted at rest');
        $this->assertDatabaseHas('consents', ['user_id' => $patient->id, 'purpose' => 'booking_terms', 'version' => 'v1']);
        $this->assertDatabaseHas('appointment_history', ['appointment_id' => $row->id, 'event' => 'created', 'to_status' => 'pending_confirmation', 'actor_id' => $patient->id]);
        $this->assertDatabaseHas('notification_intents', ['appointment_id' => $row->id, 'recipient_id' => $this->doctor->user_id, 'event' => 'appointment.created']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'appointment.created', 'entity_id' => (string) $row->id]);

        // Both modes share the doctor's time (G-06): the slot is gone online AND in-clinic.
        $this->assertNotContains(self::MON_10, $this->slotStarts($this->doctor));
        $this->assertNotContains(self::MON_10, $this->slotStarts($this->doctor, 'in_clinic'));
        $this->assertContains(self::MON_1020, $this->slotStarts($this->doctor));
    }

    public function test_idempotency_key_replays_and_rejects_reuse(): void
    {
        $this->sign($this->patient());
        $payload = $this->payload($this->doctor);
        $this->postJson('/api/v1/appointments', $payload)->assertErrorCode('IDEMPOTENCY_KEY_REQUIRED', 428);

        $first = $this->book($payload, 'booking-key-0001')->assertCreated()->json('data.reference');
        $this->book($payload, 'booking-key-0001')->assertCreated()->assertJsonPath('data.reference', $first);
        $this->assertSame(1, Appointment::count());
        $this->book($this->payload($this->doctor, self::MON_1020), 'booking-key-0001')->assertErrorCode('IDEMPOTENCY_KEY_REUSED', 409);

        // A different user with the same key is a different scope.
        $this->sign($this->patient());
        $this->book($this->payload($this->doctor, self::MON_1020), 'booking-key-0001')->assertCreated();
    }

    public function test_booking_rejects_taken_misaligned_stale_and_ineligible_requests(): void
    {
        $this->booked($this->patient(), $this->doctor);
        $patient = $this->sign($this->patient());

        $this->book($this->payload($this->doctor))->assertErrorCode('SLOT_UNAVAILABLE', 409);
        $this->book($this->payload($this->doctor, '2026-12-14T04:35:00+00:00'))->assertErrorCode('SLOT_UNAVAILABLE', 409);
        // Inside the 60-minute lead time (now is 07:00 IST).
        $this->book($this->payload($this->doctor, '2026-12-14T01:50:00+00:00'))->assertErrorCode('SLOT_UNAVAILABLE', 409);
        $this->book([...$this->payload($this->doctor, self::MON_1020), 'quoted_fee_minor' => 100])->assertErrorCode('QUOTE_CHANGED', 409)
            ->assertJsonPath('error.details.fee_minor', 40000);
        $this->book([...$this->payload($this->doctor, self::MON_1020), 'consent_version' => 'v0'])->assertErrorCode('CONSENT_OUTDATED', 409);
        $this->book([...$this->payload($this->doctor, self::MON_1020), 'starts_at' => '2026-12-14 04:50:00'])->assertFieldErrors('starts_at');
        $this->book([...$this->payload($this->doctor, self::MON_1020), 'consent' => false])->assertFieldErrors('consent');
        $this->book([...$this->payload($this->doctor, self::MON_1020), 'confirm' => true])->assertFieldErrors('confirm');

        // FR-APT-021: the same patient cannot be with two doctors at once.
        $this->travel(61)->seconds();   // past the 10-per-minute booking rate limit
        $this->book($this->payload($this->doctor, self::MON_1020))->assertCreated();
        $other = DoctorProfile::where('slug', 'mira-cedar')->firstOrFail();
        $this->book($this->payload($other, self::MON_1020))->assertErrorCode('PATIENT_OVERLAP', 409);

        config(['uhc.patient_email_verification_required' => true]);
        $this->sign(User::factory()->patient()->unverified()->create());
        $this->book($this->payload($this->doctor, self::MON_11))->assertErrorCode('EMAIL_NOT_VERIFIED', 403);
        $this->sign($this->receptionist());
        $this->book($this->payload($this->doctor, self::MON_11))->assertErrorCode('FORBIDDEN', 403);
        $this->book($this->payload($this->doctor, self::MON_11, extra: ['patient_id' => (string) $patient->patientProfile->id, 'reason_for_visit' => 'x']))->assertFieldErrors('reason_for_visit');

        $this->doctor->update(['published_at' => null]);
        $this->sign($patient);
        $this->book($this->payload($this->doctor, self::MON_11))->assertErrorCode('DOCTOR_UNAVAILABLE', 409);
    }

    public function test_new_patient_can_book_when_email_verification_is_disabled(): void
    {
        config(['uhc.patient_email_verification_required' => false]);
        $this->postJson('/api/v1/auth/register', [
            'email' => 'new-patient@example.com',
            'password' => 'Secret@123',
            'accept_terms' => true,
            'adult_declaration' => true,
        ])->assertCreated()->assertJsonPath('data.email_verified', false);
        $this->sign(User::where('email', 'new-patient@example.com')->firstOrFail());

        $this->book($this->payload($this->doctor))->assertCreated()
            ->assertJsonPath('data.status', 'pending_confirmation');
    }

    public function test_pending_booking_expires_on_read_and_the_job_records_it(): void
    {
        $ref = $this->booked($this->patient(), $this->doctor);
        $this->at('2026-12-14 09:00');   // exactly expires_at: the boundary expires (RULE-APT-03)
        $this->getJson('/api/v1/appointments/'.$ref)->assertOk()->assertJsonPath('data.status', 'expired')->assertJsonPath('data.allowed_actions', []);
        $this->assertContains(self::MON_10, $this->slotStarts($this->doctor), 'an expired hold frees the slot before the job runs');
        $this->sign($this->doctor->user);
        $this->act($ref, 'confirm')->assertErrorCode('BOOKING_EXPIRED', 409);
        $this->getJson('/api/v1/appointments?status=expired&as=doctor')->assertOk()->assertJsonPath('meta.total', 1);

        $this->artisan('uhc:expire-bookings')->assertSuccessful();
        $a = Appointment::where('reference', $ref)->firstOrFail();
        $this->assertSame('expired', $a->status->value);
        $this->assertDatabaseHas('appointment_history', ['appointment_id' => $a->id, 'event' => 'expired', 'actor_id' => null]);
        $this->assertDatabaseHas('notification_intents', ['appointment_id' => $a->id, 'event' => 'appointment.expired']);
    }

    public function test_confirmation_and_cancellation_rules(): void
    {
        $patient = $this->patient();
        $ref = $this->booked($patient, $this->doctor);

        // Another doctor cannot even see it.
        $this->sign(DoctorProfile::where('slug', 'mira-cedar')->firstOrFail()->user);
        $this->getJson('/api/v1/appointments/'.$ref)->assertErrorCode('NOT_FOUND', 404);
        $this->act($ref, 'confirm')->assertErrorCode('NOT_FOUND', 404);

        $this->sign($this->doctor->user);
        $this->act($ref, 'reject')->assertFieldErrors('reason');
        $this->act($ref, 'confirm')->assertOk()->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.expires_at', null);
        $this->act($ref, 'confirm')->assertErrorCode('INVALID_TRANSITION', 409);

        // Patient cutoff: 2 hours before the start.
        $this->at('2026-12-14 08:30');
        $this->sign($patient);
        $this->getJson('/api/v1/appointments/'.$ref)->assertJsonPath('data.blocked_reason.cancel', 'CANCELLATION_CUTOFF');
        $this->act($ref, 'cancel')->assertErrorCode('CANCELLATION_CUTOFF', 409);
        $this->sign($this->receptionist());
        $this->act($ref, 'cancel')->assertFieldErrors('reason');
        $this->act($ref, 'cancel', ['reason' => 'Doctor called in sick'])->assertOk()->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.status_reason', 'Doctor called in sick');
        $this->act($ref, 'cancel', ['reason' => 'again'])->assertErrorCode('INVALID_TRANSITION', 409);

        // The patient may cancel a pending booking any time before expiry, without a reason.
        $second = $this->booked($patient, $this->doctor, self::MON_11);
        $this->act($second, 'cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertContains(self::MON_11, $this->slotStarts($this->doctor));
    }

    public function test_listing_is_scoped_and_clinical_text_stays_private(): void
    {
        $alice = $this->patient();
        $ref = $this->booked($alice, $this->doctor, extra: ['reason_for_visit' => 'Private note']);
        $bob = $this->patient();
        $this->booked($bob, DoctorProfile::where('slug', 'mira-cedar')->firstOrFail(), self::MON_11);

        $this->sign($alice);
        $this->getJson('/api/v1/appointments')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('meta.as', 'patient')
            ->assertJsonPath('data.0.reference', $ref)->assertJsonMissingPath('data.0.reason_for_visit')->assertJsonMissingPath('data.0.patient.phone');
        $this->getJson('/api/v1/appointments?as=staff')->assertErrorCode('FORBIDDEN', 403);
        $this->sign($bob);
        $this->getJson('/api/v1/appointments/'.$ref)->assertErrorCode('NOT_FOUND', 404);
        $this->getJson('/api/v1/appointments/'.$ref.'/history')->assertErrorCode('NOT_FOUND', 404);

        $this->sign($this->doctor->user);
        $this->getJson('/api/v1/appointments')->assertJsonPath('meta.as', 'doctor')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/appointments/'.$ref)->assertJsonPath('data.reason_for_visit', 'Private note')->assertJsonMissingPath('data.patient.phone');

        $this->sign($this->receptionist());
        $list = $this->getJson('/api/v1/appointments?from=2026-12-14&to=2026-12-14')->assertJsonPath('meta.as', 'staff')->assertJsonPath('meta.total', 2);
        $this->assertStringContainsString('•', $list->json('data.0.patient.phone'));
        $this->getJson('/api/v1/appointments?q='.strtolower($ref))->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/appointments/'.$ref)->assertOk()->assertJsonPath('data.patient.phone', $alice->phone)
            ->assertJsonMissingPath('data.reason_for_visit');
        $this->getJson('/api/v1/appointments/'.$ref.'/history')->assertOk()->assertJsonPath('data.0.event', 'created')
            ->assertJsonPath('data.0.actor', 'patient')->assertJsonPath('data.0.actor_name', $alice->name);
    }

    public function test_a_visit_finished_early_counts_as_past_straight_away(): void
    {
        $alice = $this->patient();
        $ref = $this->booked($alice, $this->doctor);
        // Booked Monday 10:00; it is Monday 07:00 now, so it is upcoming.
        $this->sign($alice);
        $this->getJson('/api/v1/appointments?scope=upcoming')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/appointments?scope=past')->assertJsonPath('meta.total', 0);

        // Completed before the booked end time: it moves to Past at once and leaves Upcoming.
        Appointment::where('reference', $ref)->update(['status' => 'completed']);
        $this->getJson('/api/v1/appointments?scope=upcoming')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/appointments?scope=past')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.reference', $ref);
    }

    public function test_availability_summary_counts_free_slots_per_day_and_site_info_quotes_policy(): void
    {
        $url = '/api/v1/doctors/'.$this->doctor->slug.'/availability?mode=online';
        $days = collect($this->getJson($url)->assertOk()->assertJsonCount(30, 'data')->json('data'))->keyBy('date');
        // Today (Mon 14 Dec, 07:00 IST, 60-minute lead): 10:00–13:00 in 20-minute slots = 9. Weekends are closed.
        $this->assertSame(9, $days['2026-12-14']['free']);
        $this->assertSame(0, $days['2026-12-19']['free']);

        $this->booked($this->patient(), $this->doctor);
        $this->getJson($url)->assertJsonPath('data.0.free', 8);
        $this->getJson('/api/v1/doctors/'.$this->doctor->slug.'/availability')->assertFieldErrors('mode');
        $this->getJson('/api/v1/doctors/tara-reed/availability?mode=online')->assertNotFound();

        $this->getJson('/api/v1/site-info')->assertOk()
            ->assertJsonPath('data.booking.terms_version', 'v1')->assertJsonPath('data.booking.cancel_cutoff_hours', 2)
            ->assertJsonPath('data.booking.pending_expiry_minutes', 120)->assertJsonPath('data.booking.advance_days', 30);
    }

    public function test_settings_drive_expiry_and_cutoff(): void
    {
        Settings::set('booking.pending_expiry_minutes', 30);
        $ref = $this->booked($this->patient(), $this->doctor);
        $this->getJson('/api/v1/appointments/'.$ref)->assertJsonPath('data.expires_at', '2026-12-14T02:00:00+00:00');
    }
}
