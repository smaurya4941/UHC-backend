<?php

namespace Tests\Feature\Rentals;

use App\Enums\EnquiryStatus;
use App\Models\ClinicAllocation;
use App\Models\ClinicBlock;
use App\Models\ClinicReservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Tenants, reservations and allocations (Phase 2 §6.8, §6.11). Time is frozen at Mon 2026-12-14 07:00 IST. */
class TenancyTest extends TestCase
{
    use BuildsRentals, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2026-12-14 07:00');
    }

    private function hold(int $clinic, int $enquiry, string $from = '2027-01-01', string $to = '2027-04-01')
    {
        return $this->idemPost('/api/v1/admin/reservations', ['clinic_id' => $clinic, 'enquiry_id' => $enquiry, 'starts_on' => $from, 'ends_on' => $to]);
    }

    private function allocate(array $payload, ?string $key = null)
    {
        return $this->idemPost('/api/v1/admin/allocations', $payload, $key);
    }

    public function test_a_tenant_needs_no_account_and_verification_is_a_server_action(): void
    {
        $admin = $this->admin();
        $id = $this->postJson('/api/v1/admin/tenants', ['name' => 'Demo Tenant 01', 'phone' => '98100 00010'])->assertCreated()->assertJsonPath('data.verified', false)->assertJsonPath('data.user_id', null)->json('data.id');
        $this->assertSame(1, User::count());                                   // only the admin: no account, no role granted
        // Verification fields cannot be mass-assigned.
        $this->patchJson("/api/v1/admin/tenants/{$id}", ['name' => 'Demo Tenant 01', 'verified_at' => now()->toIso8601String(), 'verified_by' => $admin->id])->assertOk()->assertJsonPath('data.verified', false);
        $this->postJson("/api/v1/admin/tenants/{$id}/verify", [])->assertFieldErrors('verification_reference');
        $this->postJson("/api/v1/admin/tenants/{$id}/verify", ['verification_reference' => 'OFFLINE-ID-77'])->assertOk()->assertJsonPath('data.verified', true);
        // A material change voids it; existing tenancies are not touched.
        $this->patchJson("/api/v1/admin/tenants/{$id}", ['phone' => '98100 00011'])->assertOk()->assertJsonPath('data.verified', false)->assertJsonPath('data.verification_reference', null);
    }

    public function test_linking_an_account_needs_a_verified_tenant_and_staff_confirmation_and_grants_nothing(): void
    {
        $this->admin();
        $doctorUser = User::factory()->doctor()->withMfa()->create();
        $t = $this->tenant(false);
        $link = fn (array $b) => $this->postJson("/api/v1/admin/tenants/{$t->id}/link-user", $b);
        $link(['user_id' => $doctorUser->id, 'identity_confirmed' => true])->assertErrorCode('TENANT_NOT_VERIFIED', 409);
        $t->update(['verified_at' => now(), 'verified_by' => $doctorUser->id, 'verification_reference' => 'R-1']);
        $link(['user_id' => $doctorUser->id, 'identity_confirmed' => false])->assertFieldErrors('identity_confirmed');
        $roles = $doctorUser->roles();
        $link(['user_id' => $doctorUser->id, 'identity_confirmed' => true])->assertOk()->assertJsonPath('data.user_id', (string) $doctorUser->id);
        $this->assertEquals($roles, $doctorUser->fresh()->roles());
        $other = $this->tenant(true, ['phone' => '+919810000099']);
        $this->postJson("/api/v1/admin/tenants/{$other->id}/link-user", ['user_id' => $doctorUser->id, 'identity_confirmed' => true])->assertErrorCode('ACCOUNT_ALREADY_LINKED', 409);
    }

    public function test_allocation_preconditions(): void
    {
        $this->admin();
        $c = $this->clinic();
        $verified = $this->tenant();
        $this->allocate($this->allocationPayload($c, $this->tenant(false)))->assertErrorCode('TENANT_NOT_VERIFIED', 409);
        $this->allocate($this->allocationPayload($c, $verified, ['agreement_confirmed' => false]))->assertErrorCode('AGREEMENT_NOT_CONFIRMED', 409);
        $this->allocate($this->allocationPayload($c, $verified, ['enquiry_id' => $this->enquiry(EnquiryStatus::UnderDiscussion)->id]))->assertErrorCode('ENQUIRY_NOT_ACCEPTED', 409);
        $this->allocate($this->allocationPayload($c, $verified, ['ends_on' => '2027-01-10']))->assertFieldErrors('ends_on');            // shorter than 1 month
        $this->allocate($this->allocationPayload($c, $verified, ['starts_on' => '2026-12-01']))->assertFieldErrors('reason');          // backdated needs a reason
        $this->allocate($this->allocationPayload($c, $verified, ['rent_minor' => -1]))->assertFieldErrors('rent_minor');
        $c->update(['operational_status' => 'inactive']);
        $this->allocate($this->allocationPayload($c, $verified))->assertErrorCode('CLINIC_UNAVAILABLE', 409);
        $this->assertSame(0, ClinicAllocation::count());
    }

    public function test_direct_allocation_overlap_adjacency_and_maintenance(): void
    {
        $this->admin();
        $c = $this->clinic();
        $t = $this->tenant();
        $first = $this->allocate($this->allocationPayload($c, $t))->assertCreated()->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.last_day', '2027-03-31')->json('data.id');
        // Any overlap fails, with a different start date too (no unique index could catch this).
        $this->allocate($this->allocationPayload($c, $t, ['starts_on' => '2027-03-15', 'ends_on' => '2027-06-15']))->assertErrorCode('CLINIC_UNAVAILABLE', 409);
        $this->allocate($this->allocationPayload($c, $t, ['starts_on' => '2026-12-20', 'ends_on' => '2027-01-20']))->assertErrorCode('CLINIC_UNAVAILABLE', 409);
        // The next tenancy may start on the exact day the first one ends.
        $this->allocate($this->allocationPayload($c, $t, ['starts_on' => '2027-04-01', 'ends_on' => '2027-07-01']))->assertCreated();
        // Planned maintenance over a tenancy is refused; a block in a free gap is fine.
        $this->postJson("/api/v1/admin/clinics/{$c->id}/blocks", ['starts_on' => '2027-02-01', 'ends_on' => '2027-02-03', 'reason' => 'AC servicing'])->assertErrorCode('CLINIC_UNAVAILABLE', 409);
        $this->postJson("/api/v1/admin/clinics/{$c->id}/blocks", ['starts_on' => '2027-08-01', 'ends_on' => '2027-08-03', 'reason' => 'AC servicing'])->assertCreated();
        $this->allocate($this->allocationPayload($c, $t, ['starts_on' => '2027-07-01', 'ends_on' => '2027-09-01']))->assertErrorCode('CLINIC_UNAVAILABLE', 409);   // blocked
        $this->assertNotNull($first);
    }

    public function test_price_changes_never_touch_agreed_terms_and_amend_keeps_history(): void
    {
        $admin = $this->admin();
        $c = $this->clinic();
        $t = $this->tenant();
        $id = $this->allocate($this->allocationPayload($c, $t))->assertCreated()->json('data.id');
        $this->putJson("/api/v1/admin/clinics/{$c->id}/pricing", ['rent_minor' => 9900000, 'deposit_minor' => 1, 'show_price' => false, 'reason' => 'New rate card'])->assertOk();
        $this->getJson("/api/v1/admin/allocations/{$id}")->assertJsonPath('data.rent_minor', 2500000)->assertJsonPath('data.deposit_minor', 5000000);

        $this->postJson("/api/v1/admin/allocations/{$id}/amend", ['rent_minor' => 2700000, 'ends_on' => '2027-06-30', 'inclusions' => 'AC, cabin, reception', 'reason' => 'Renewal'])
            ->assertOk()->assertJsonPath('data.rent_minor', 2700000)->assertJsonPath('data.ends_on', '2027-06-30');
        $log = \App\Models\AuditLog::where('action', 'allocation.amended')->firstOrFail();
        $this->assertSame(2500000, $log->before_safe['rent_minor']);
        $this->assertSame('2027-04-01', $log->before_safe['ends_on']);
        $this->assertSame($admin->id, $log->actor_id);
        $this->postJson("/api/v1/admin/allocations/{$id}/amend", ['reason' => 'No change'])->assertStatus(422);

        // Extending into the next tenant's period is refused.
        $this->allocate($this->allocationPayload($c, $t, ['starts_on' => '2027-06-30', 'ends_on' => '2027-09-30']))->assertCreated();
        $this->postJson("/api/v1/admin/allocations/{$id}/amend", ['ends_on' => '2027-07-15', 'reason' => 'Too far'])->assertErrorCode('CLINIC_UNAVAILABLE', 409);
    }

    public function test_early_termination_keeps_original_dates_and_frees_the_rest(): void
    {
        $this->admin();
        $c = $this->clinic();
        $t = $this->tenant();
        $id = $this->allocate($this->allocationPayload($c, $t, ['starts_on' => '2026-12-14', 'ends_on' => '2027-06-14']))->assertCreated()->assertJsonPath('data.status', 'active')->json('data.id');
        $post = fn (string $a, array $d) => $this->postJson("/api/v1/admin/allocations/{$id}/{$a}", $d);
        $post('cancel', ['reason' => 'Never started'])->assertErrorCode('INVALID_STATUS_TRANSITION', 409);       // already active
        $post('terminate', ['effective_end' => '2026-12-01', 'reason' => 'Too early'])->assertFieldErrors('effective_end');
        $post('terminate', ['effective_end' => '2027-06-14', 'reason' => 'Not early'])->assertFieldErrors('effective_end');
        $post('terminate', ['effective_end' => '2027-05-01', 'reason' => 'Early handover'])->assertOk()
            ->assertJsonPath('data.status', 'terminated')->assertJsonPath('data.ends_on', '2027-06-14')->assertJsonPath('data.effective_end', '2027-05-01')->assertJsonPath('meta.appointments_to_review', 0);
        // Still occupied until the handover day, free from then on.
        $this->allocate($this->allocationPayload($c, $t, ['starts_on' => '2027-04-01', 'ends_on' => '2027-07-01']))->assertErrorCode('CLINIC_UNAVAILABLE', 409);
        $this->allocate($this->allocationPayload($c, $t, ['starts_on' => '2027-05-01', 'ends_on' => '2027-08-01']))->assertCreated();
        $post('amend', ['rent_minor' => 1, 'reason' => 'x y z'])->assertErrorCode('INVALID_STATUS_TRANSITION', 409);   // terminal
    }

    public function test_a_future_tenancy_can_be_cancelled_before_it_starts(): void
    {
        $this->admin();
        $c = $this->clinic();
        $id = $this->allocate($this->allocationPayload($c, $this->tenant()))->assertCreated()->json('data.id');
        $this->postJson("/api/v1/admin/allocations/{$id}/cancel", ['reason' => 'Agreement fell through'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->allocate($this->allocationPayload($c, $this->tenant()))->assertCreated();                       // cancelled no longer blocks
    }

    public function test_reservation_blocks_others_and_expires_without_the_scheduler(): void
    {
        $this->admin();
        $c = $this->clinic();
        $e = $this->enquiry();
        $id = $this->hold($c->id, $e->id)->assertCreated()->assertJsonPath('data.status', 'active')->json('data.id');
        $this->assertSame(now()->addHours(48)->toIso8601String(), \App\Models\ClinicReservation::find($id)->expires_at->toIso8601String());
        $this->hold($c->id, $this->enquiry()->id, '2027-02-01', '2027-03-01')->assertErrorCode('CLINIC_UNAVAILABLE', 409);
        $this->hold($c->id, $this->enquiry()->id, '2027-04-01', '2027-05-01')->assertCreated();                // adjacent is fine
        $this->hold($c->id, $this->enquiry(EnquiryStatus::Rejected)->id, '2027-08-01', '2027-09-01')->assertErrorCode('ENQUIRY_CLOSED', 409);

        // 48 h later the hold no longer blocks, although no scheduler ran, and the API reads it as expired.
        $this->travel(49)->hours();
        $this->getJson("/api/v1/admin/reservations/{$id}")->assertJsonPath('data.status', 'expired');
        $this->allocate($this->allocationPayload($c, $this->tenant(), ['starts_on' => '2027-01-01', 'ends_on' => '2027-03-01']))->assertCreated();
        $this->postJson("/api/v1/admin/reservations/{$id}/release", ['reason' => 'Late'])->assertErrorCode('RESERVATION_EXPIRED', 409);
    }

    public function test_reservation_converts_atomically_exactly_once(): void
    {
        $this->admin();
        $c = $this->clinic();
        $t = $this->tenant();
        $e = $this->enquiry();
        $rid = $this->hold($c->id, $e->id)->assertCreated()->json('data.id');
        $payload = $this->allocationPayload($c, $t, ['reservation_id' => $rid, 'enquiry_id' => $e->id]);

        $this->allocate($payload)->assertCreated();
        $this->assertSame(1, ClinicAllocation::count());
        $this->assertSame('converted', ClinicReservation::find($rid)->status->value);
        $this->allocate($payload)->assertErrorCode('INVALID_STATUS_TRANSITION', 409);       // second conversion of the same hold
        $this->assertSame(1, ClinicAllocation::count());
        $this->postJson("/api/v1/admin/reservations/{$rid}/release", ['reason' => 'Too late'])->assertErrorCode('INVALID_STATUS_TRANSITION', 409);
    }

    public function test_conversion_must_match_the_hold_and_a_failure_keeps_the_hold(): void
    {
        $this->admin();
        $c = $this->clinic();
        $t = $this->tenant();
        $e = $this->enquiry();
        $rid = $this->hold($c->id, $e->id)->assertCreated()->json('data.id');
        $this->allocate($this->allocationPayload($c, $t, ['reservation_id' => $rid, 'ends_on' => '2027-05-01']))->assertFieldErrors('reservation_id');   // different dates
        $this->allocate($this->allocationPayload($c, $t, ['reservation_id' => $rid, 'enquiry_id' => $this->enquiry()->id]))->assertFieldErrors('reservation_id');

        // An emergency block lands inside the held period; the conversion fails and the hold survives intact.
        $this->postJson("/api/v1/admin/clinics/{$c->id}/blocks", ['starts_on' => '2027-02-01', 'ends_on' => '2027-02-04', 'reason' => 'Burst pipe', 'emergency' => true])
            ->assertCreated()->assertJsonCount(1, 'meta.conflicts');
        $this->allocate($this->allocationPayload($c, $t, ['reservation_id' => $rid]))->assertErrorCode('CLINIC_UNAVAILABLE', 409);
        $this->assertSame(0, ClinicAllocation::count());
        $this->assertSame('active', ClinicReservation::find($rid)->status->value);
        $this->postJson('/api/v1/admin/clinic-blocks/'.ClinicBlock::first()->id.'/release', ['reason' => 'Fixed'])->assertOk();
        $this->allocate($this->allocationPayload($c, $t, ['reservation_id' => $rid]))->assertCreated();
    }

    public function test_an_expired_hold_cannot_be_converted(): void
    {
        $this->admin();
        $c = $this->clinic();
        $rid = $this->hold($c->id, ($e = $this->enquiry())->id)->assertCreated()->json('data.id');
        $this->travel(49)->hours();
        $this->allocate($this->allocationPayload($c, $this->tenant(), ['reservation_id' => $rid]))->assertErrorCode('RESERVATION_EXPIRED', 409);
        $this->assertNotNull($e);
    }

    public function test_retrying_a_creation_with_the_same_key_creates_it_once(): void
    {
        $this->admin();
        $c = $this->clinic();
        $payload = $this->allocationPayload($c, $this->tenant());
        $id = $this->allocate($payload, 'alloc-key-0001')->assertCreated()->json('data.id');
        $this->allocate($payload, 'alloc-key-0001')->assertOk()->assertJsonPath('data.id', $id);
        $this->assertSame(1, ClinicAllocation::count());
        $this->postJson('/api/v1/admin/allocations', $payload)->assertErrorCode('IDEMPOTENCY_KEY_REQUIRED', 428);
    }

    public function test_every_write_is_audited(): void
    {
        $colleague = User::factory()->admin()->withMfa()->create();
        $admin = $this->admin();
        $c = $this->clinic();
        $id = $this->allocate($this->allocationPayload($c, $this->tenant()))->assertCreated()->json('data.id');
        $this->assertDatabaseHas('audit_logs', ['action' => 'allocation.created', 'actor_id' => $admin->id]);
        // Other rental staff are told (outbox row); the person who acted is not.
        $this->assertDatabaseHas('notification_intents', ['event' => 'rental.allocation_created', 'subject_ref' => 'allocation:'.$id, 'recipient_id' => $colleague->id]);
        $this->assertDatabaseMissing('notification_intents', ['event' => 'rental.allocation_created', 'recipient_id' => $admin->id]);
    }
}
