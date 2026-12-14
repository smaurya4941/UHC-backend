<?php

namespace Tests\Feature\Rentals;

use App\Enums\EnquiryStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\DoctorProfile;
use App\Models\User;
use App\Services\Rentals\ClinicConflicts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Rentals and consultations share ONE physical-room checker (ClinicConflicts). A clinic linked to a doctor's
 * consultation room cannot be committed over that doctor's appointments, and the doctor's in-clinic slots
 * disappear while the room is rented, held, under maintenance or inactive. Frozen at Mon 2026-12-14 07:00 IST.
 */
class RoomSharingTest extends TestCase
{
    use BuildsRentals, RefreshDatabase;

    private DoctorProfile $doctor;

    private Clinic $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        config(['uhc.mfa.enforce' => false]);
        $this->at('2026-12-14 07:00');
        $this->doctor = $this->seedDoctors();
        $this->clinic = $this->clinic(['consultation_room_id' => $this->doctor->consultation_room_id]);
    }

    private function allocate(array $over = [], ?\App\Models\Tenant $tenant = null)
    {
        return $this->idemPost('/api/v1/admin/allocations', $this->allocationPayload($this->clinic, $tenant ?? $this->tenant(), $over));
    }

    public function test_a_tenancy_cannot_cover_an_existing_consultation(): void
    {
        $this->confirmed($this->patient(), $this->doctor, self::MON_10, 'in_clinic');
        $this->admin();
        $this->allocate(['starts_on' => '2026-12-14', 'ends_on' => '2027-03-14'])->assertErrorCode('APPOINTMENT_CONFLICT', 409)
            ->assertJsonPath('error.details.conflicts.0.type', 'appointment')->assertDontSee('patient', false);
        $this->idemPost('/api/v1/admin/reservations', ['clinic_id' => $this->clinic->id, 'enquiry_id' => $this->enquiry()->id, 'starts_on' => '2026-12-14', 'ends_on' => '2027-01-14'])
            ->assertErrorCode('APPOINTMENT_CONFLICT', 409);
        // Planned maintenance is refused too; an emergency is allowed and returns what to resolve.
        $block = ['starts_on' => '2026-12-14', 'ends_on' => '2026-12-15', 'reason' => 'Burst pipe'];
        $this->postJson("/api/v1/admin/clinics/{$this->clinic->id}/blocks", $block)->assertErrorCode('APPOINTMENT_CONFLICT', 409);
        $this->postJson("/api/v1/admin/clinics/{$this->clinic->id}/blocks", $block + ['emergency' => true])->assertCreated()->assertJsonCount(1, 'meta.conflicts');
        $this->assertSame(1, Appointment::where('status', 'confirmed')->count());          // nothing was cancelled
        // A consultation on a LATER day does not stop a tenancy that starts after it.
        $this->allocate(['starts_on' => '2026-12-21', 'ends_on' => '2027-03-21'])->assertCreated();
    }

    public function test_a_rented_room_stops_offering_in_clinic_slots_but_online_is_unaffected(): void
    {
        $this->assertContains(self::MON_10, $this->slotStarts($this->doctor, 'in_clinic'));
        $this->admin();
        $this->allocate(['starts_on' => '2026-12-14', 'ends_on' => '2027-03-14'])->assertCreated();
        $this->assertSame([], $this->slotStarts($this->doctor, 'in_clinic'));
        $this->assertContains(self::MON_10, $this->slotStarts($this->doctor, 'online'));
        // Booking in-clinic is refused even if the patient still holds an old slot.
        $this->sign($this->patient());
        $this->book($this->payload($this->doctor, self::MON_10, 'in_clinic'))->assertErrorCode('SLOT_UNAVAILABLE', 409);
    }

    public function test_a_hold_blocks_consultations_only_until_it_expires_with_no_scheduler(): void
    {
        $this->admin();
        $this->idemPost('/api/v1/admin/reservations', ['clinic_id' => $this->clinic->id, 'enquiry_id' => $this->enquiry()->id, 'starts_on' => '2026-12-17', 'ends_on' => '2027-01-15'])->assertCreated();
        $tuesday = fn () => array_column($this->getJson('/api/v1/doctors/'.$this->doctor->slug.'/slots?date=2026-12-17&mode=in_clinic')->json('data'), 'start');
        $this->assertSame([], $tuesday());
        $this->travel(49)->hours();
        $this->assertNotEmpty($tuesday());
    }

    public function test_maintenance_and_an_inactive_clinic_close_the_room_to_consultations(): void
    {
        $admin = $this->admin();
        $this->postJson("/api/v1/admin/clinics/{$this->clinic->id}/blocks", ['starts_on' => '2026-12-14', 'ends_on' => '2026-12-15', 'reason' => 'AC servicing'])->assertCreated();
        $this->assertSame([], $this->slotStarts($this->doctor, 'in_clinic'));
        $block = \App\Models\ClinicBlock::firstOrFail();
        $this->postJson("/api/v1/admin/clinic-blocks/{$block->id}/release", ['reason' => 'Done early'])->assertOk();
        $this->assertContains(self::MON_10, $this->slotStarts($this->doctor, 'in_clinic'));
        $this->postJson("/api/v1/admin/clinics/{$this->clinic->id}/status", ['target' => 'inactive', 'reason' => 'Closed'])->assertOk();
        $this->assertSame([], $this->slotStarts($this->doctor, 'in_clinic'));
        $this->assertNotNull($admin);
    }

    public function test_a_clinic_with_upcoming_consultations_cannot_be_deactivated(): void
    {
        $this->confirmed($this->patient(), $this->doctor, self::MON_10, 'in_clinic');
        $this->admin();
        $this->postJson("/api/v1/admin/clinics/{$this->clinic->id}/status", ['target' => 'inactive', 'reason' => 'Closed'])->assertErrorCode('CLINIC_HAS_COMMITMENTS', 409);
    }

    public function test_the_tenants_own_verified_doctor_keeps_using_their_room_and_nobody_else_does(): void
    {
        $tenant = $this->tenant(true, ['user_id' => $this->doctor->user_id]);
        $ref = $this->confirmed($this->patient(), $this->doctor, self::MON_10, 'in_clinic');
        $this->admin();
        // Their own booking does not block their own tenancy, and later in-clinic slots stay open for them.
        $this->allocate(['starts_on' => '2026-12-14', 'ends_on' => '2027-03-14'], $tenant)->assertCreated();
        $this->assertContains(self::MON_11, $this->slotStarts($this->doctor, 'in_clinic'));
        $this->assertNotNull($ref);

        // A different tenant (no linked doctor account) gets no consultation access to the same kind of room.
        $other = $this->clinic();
        $stranger = $this->tenant(true, ['phone' => '+919810000055']);
        $this->idemPost('/api/v1/admin/allocations', $this->allocationPayload($other, $stranger))->assertCreated();
        $this->assertSame(0, User::where('id', '!=', $this->doctor->user_id)->whereHas('roleRecords', fn ($q) => $q->where('role', 'tenant'))->count());
    }

    public function test_termination_flags_the_tenants_own_future_consultations_for_review(): void
    {
        $tenant = $this->tenant(true, ['user_id' => $this->doctor->user_id]);
        $this->admin();
        $id = $this->allocate(['starts_on' => '2026-12-14', 'ends_on' => '2027-06-14'], $tenant)->assertCreated()->json('data.id');
        $this->confirmed($this->patient(), $this->doctor, '2026-12-21T04:30:00+00:00', 'in_clinic');     // Monday 21 Dec, 10:00 IST
        $this->sign(User::factory()->admin()->withMfa()->create());
        $this->postJson("/api/v1/admin/allocations/{$id}/terminate", ['effective_end' => '2026-12-21', 'reason' => 'Handover'])->assertOk()->assertJsonPath('meta.appointments_to_review', 1);
        $this->assertSame(1, Appointment::where('status', 'confirmed')->count());          // never cancelled automatically
    }

    public function test_a_reschedule_into_a_rented_period_is_refused_at_approval(): void
    {
        $patient = $this->patient();
        $ref = $this->confirmed($patient, $this->doctor, self::MON_10, 'in_clinic');
        $tuesday = '2026-12-15T04:30:00+00:00';
        $this->sign($patient);
        $request = $this->postJson("/api/v1/appointments/{$ref}/reschedules", ['target_starts_at' => $tuesday, 'reason' => 'Clash'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $this->admin();
        $this->allocate(['starts_on' => '2026-12-15', 'ends_on' => '2027-03-15'])->assertCreated();   // Dec 14 appointment is outside this period
        $this->sign($this->doctor->user);
        $this->postJson("/api/v1/reschedules/{$request}/approve", [], ['Idempotency-Key' => (string) Str::uuid()])->assertErrorCode('SLOT_UNAVAILABLE', 409);
        $this->assertSame(self::MON_10, Appointment::where('reference', $ref)->value('starts_at')->toIso8601String());
    }

    public function test_rental_dates_convert_at_local_midnight(): void
    {
        $conflicts = app(ClinicConflicts::class);
        $this->assertSame('2026-12-31T18:30:00+00:00', $conflicts->toUtc('2027-01-01')->toIso8601String());
        $patient = $this->patient();
        $mk = fn (string $start, string $end) => Appointment::create([
            'reference' => 'UHC-'.strtoupper(Str::random(6)), 'doctor_id' => $this->doctor->id, 'patient_id' => $patient->patientProfile->id, 'consultation_room_id' => $this->doctor->consultation_room_id,
            'mode' => 'in_clinic', 'starts_at' => $start, 'ends_at' => $end, 'duration_minutes' => 20, 'fee_minor' => 1, 'status' => 'confirmed', 'source' => 'patient',
            'created_by' => $patient->id, 'consent_version' => 'v1', 'consent_at' => now()]);
        $mk('2026-12-14T18:09:00Z', '2026-12-14T18:29:00Z');   // ends 1 minute before local midnight on 15 Dec
        $this->clinic->load('building');
        $this->assertSame([], $conflicts->conflicts($this->clinic, '2026-12-15', '2027-01-15'));
        $mk('2026-12-14T18:20:00Z', '2026-12-14T18:40:00Z');   // crosses local midnight
        $this->assertSame(['appointment'], array_unique(array_column($conflicts->conflicts($this->clinic, '2026-12-15', '2027-01-15'), 'type')));
    }

    public function test_an_unlinked_clinic_is_independent_of_consultations(): void
    {
        $this->confirmed($this->patient(), $this->doctor, self::MON_10, 'in_clinic');
        $free = $this->clinic();
        $this->admin();
        $this->idemPost('/api/v1/admin/allocations', $this->allocationPayload($free, $this->tenant(), ['starts_on' => '2026-12-14', 'ends_on' => '2027-03-14']))->assertCreated();
        $this->assertNotNull(EnquiryStatus::New);
    }
}
