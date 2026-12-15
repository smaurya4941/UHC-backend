<?php

namespace Tests\Feature\Rentals;

use App\Enums\EnquiryStatus;
use App\Models\ClinicReservation;
use App\Models\EnquiryNote;
use App\Models\RentalEnquiry;
use App\Models\RentalVisit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class EnquiryTest extends TestCase
{
    use BuildsRentals, RefreshDatabase;

    private function submit(array $data, ?string $key = null)
    {
        return $this->postJson('/api/v1/rental-enquiries', $data, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    public function test_a_guest_can_enquire_without_an_account_and_nothing_is_reserved(): void
    {
        $clinic = $this->publishedClinic();
        $res = $this->submit($this->guestPayload(['clinic_id' => $clinic->id, 'budget_minor' => 2500000, 'move_in' => '2027-03-01']))
            ->assertCreated()->assertJsonPath('data.status', 'new');
        $this->assertMatchesRegularExpression('/^ENQ-\d{4}-\d{6}$/', $res->json('data.reference'));
        $e = RentalEnquiry::firstOrFail();
        $this->assertSame('+919810000003', $e->phone);
        $this->assertSame('v1', $e->consent_version);
        $this->assertNotNull($e->consent_at);
        $this->assertSame(0, ClinicReservation::count());
        $this->assertSame(0, User::count());
        // The public cannot look an enquiry up.
        $this->getJson('/api/v1/rental-enquiries/'.$e->reference)->assertNotFound();
        $this->getJson('/api/v1/admin/enquiries')->assertUnauthorized();
    }

    public function test_validation_consent_and_eligible_clinic(): void
    {
        $this->submit($this->guestPayload(['consent' => false]))->assertFieldErrors('consent');
        $this->submit(array_diff_key($this->guestPayload(), ['consent' => 1]))->assertFieldErrors('consent');
        $this->submit($this->guestPayload(['phone' => '12345']))->assertFieldErrors('phone');
        $this->submit($this->guestPayload(['email' => 'nope']))->assertFieldErrors('email');
        $this->submit($this->guestPayload(['move_in' => '2020-01-01']))->assertFieldErrors('move_in');
        $this->submit($this->guestPayload(['budget_minor' => -5]))->assertFieldErrors('budget_minor');
        $this->submit($this->guestPayload(['clinic_id' => $this->clinic()->id]))->assertFieldErrors('clinic_id');   // unpublished
        $this->submit($this->guestPayload(['consent_version' => 'old']))->assertErrorCode('CONSENT_OUTDATED', 409);
        $this->assertSame(0, RentalEnquiry::count());
    }

    public function test_a_guest_can_enquire_with_only_the_required_contact_details_and_specialty(): void
    {
        $body = array_diff_key($this->guestPayload(), array_flip(['email', 'clinic_id', 'requirements']));
        $this->submit($body)->assertCreated();

        $enquiry = RentalEnquiry::firstOrFail();
        $this->assertNull($enquiry->email);
        $this->assertNull($enquiry->clinic_id);
        $this->assertNull($enquiry->requirements);
        $this->assertNotNull($enquiry->consent_at);
    }

    public function test_retries_return_the_same_reference_and_independent_enquiries_are_allowed(): void
    {
        $clinic = $this->publishedClinic();
        $body = $this->guestPayload(['clinic_id' => $clinic->id]);
        $first = $this->submit($body, 'retry-key-0001')->assertCreated()->json('data.reference');
        $this->submit($body, 'retry-key-0001')->assertOk()->assertJsonPath('data.reference', $first);
        $this->assertSame(1, RentalEnquiry::count());
        $this->submit(array_merge($body, ['name' => 'Changed Name']), 'retry-key-0001')->assertErrorCode('IDEMPOTENCY_KEY_REUSED', 409);
        // A second, separate enquiry for the same clinic is fine.
        $this->submit($body)->assertCreated();
        $this->assertSame(2, RentalEnquiry::count());
        $this->postJson('/api/v1/rental-enquiries', $body)->assertErrorCode('IDEMPOTENCY_KEY_REQUIRED', 428);
    }

    public function test_the_honeypot_and_the_rate_limit_stop_abuse(): void
    {
        $this->submit($this->guestPayload(['website' => 'http://spam.example']))->assertCreated();
        $this->assertSame(0, RentalEnquiry::count());

        RateLimiter::clear('rental-enquiry-hour:127.0.0.1');
        for ($i = 0; $i < 5; $i++) {
            $this->submit($this->guestPayload())->assertCreated();
        }
        $this->submit($this->guestPayload())->assertStatus(429);
    }

    public function test_a_preferred_visit_becomes_a_requested_visit(): void
    {
        $this->submit($this->guestPayload(['preferred_visit' => now()->addDays(3)->toIso8601String()]))->assertCreated();
        $this->assertSame('requested', RentalVisit::firstOrFail()->status->value);
    }

    public function test_staff_workflow_follows_the_state_machine_and_never_allocates(): void
    {
        $admin = $this->admin();
        $this->submit($this->guestPayload(['requirements' => 'Needs <script>alert(1)</script>']))->assertCreated();
        $e = RentalEnquiry::firstOrFail();
        $this->assertDatabaseHas('notification_intents', ['event' => 'rental.enquiry_received', 'recipient_id' => $admin->id]);

        $t = fn (string $target, array $extra = []) => $this->postJson("/api/v1/admin/enquiries/{$e->id}/transition", ['target' => $target] + $extra);
        $t('accepted')->assertErrorCode('INVALID_STATUS_TRANSITION', 409);
        $t('visit_scheduled')->assertErrorCode('INVALID_STATUS_TRANSITION', 409);        // only via a visit
        $this->postJson("/api/v1/admin/enquiries/{$e->id}/visits", ['scheduled_at' => now()->addDay()->toIso8601String()])->assertErrorCode('INVALID_STATUS_TRANSITION', 409);   // not contacted yet
        $t('contacted')->assertOk()->assertJsonPath('data.status', 'contacted');
        $visit = $this->postJson("/api/v1/admin/enquiries/{$e->id}/visits", ['scheduled_at' => now()->addDay()->toIso8601String()])->assertCreated()->json('data');
        $this->assertSame('visit_scheduled', $e->fresh()->status->value);

        // Reschedule keeps the earlier date in the audit trail.
        $this->postJson("/api/v1/admin/visits/{$visit['id']}/transition", ['target' => 'scheduled', 'scheduled_at' => now()->addDays(2)->toIso8601String()])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'rental_visit.rescheduled']);
        $this->postJson("/api/v1/admin/visits/{$visit['id']}/transition", ['target' => 'completed'])->assertErrorCode('INVALID_STATUS_TRANSITION', 409);   // not yet happened

        $t('under_discussion')->assertOk();
        $t('accepted')->assertOk()->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.allocated', false);
        $this->assertSame(0, ClinicReservation::count());
        $t('rejected')->assertFieldErrors('reason');
        $t('rejected', ['reason' => 'Changed plans'])->assertOk();
        $t('contacted')->assertErrorCode('INVALID_STATUS_TRANSITION', 409);             // closed stays closed

        // Stored text is returned as data (the UI renders it as text).
        $this->getJson("/api/v1/admin/enquiries/{$e->id}")->assertOk()->assertJsonPath('data.requirements', 'Needs <script>alert(1)</script>');
    }

    public function test_notes_are_append_only_and_follow_ups_are_filterable(): void
    {
        $admin = $this->admin();
        $e = $this->enquiry(EnquiryStatus::New);
        $note = $this->postJson("/api/v1/admin/enquiries/{$e->id}/notes", ['note' => 'Called, no answer'])->assertCreated()->json('data');
        $this->assertSame($admin->name, $note['author']);
        $this->expectException(\LogicException::class);
        try {
            EnquiryNote::first()->update(['note' => 'edited']);
        } finally {
            $this->patchJson("/api/v1/admin/enquiries/{$e->id}/follow-up", ['next_follow_up_at' => now()->subHour()->toIso8601String(), 'assigned_to' => $admin->id])->assertOk();
            $this->getJson('/api/v1/admin/enquiries?follow_up=due')->assertJsonPath('meta.total', 1);
            $this->patchJson("/api/v1/admin/enquiries/{$e->id}/follow-up", ['assigned_to' => $this->patient()->id])->assertFieldErrors('assigned_to');
        }
    }

    public function test_an_enquiry_with_a_live_hold_cannot_be_closed(): void
    {
        $admin = $this->admin();
        $clinic = $this->clinic();
        $e = $this->enquiry();
        ClinicReservation::create(['clinic_id' => $clinic->id, 'enquiry_id' => $e->id, 'starts_on' => now()->addDay()->toDateString(), 'ends_on' => now()->addMonths(2)->toDateString(),
            'expires_at' => now()->addHours(5), 'status' => 'active', 'actor_id' => $admin->id]);
        $this->postJson("/api/v1/admin/enquiries/{$e->id}/transition", ['target' => 'withdrawn', 'reason' => 'x y z'])->assertErrorCode('COMMITMENTS_OPEN', 409);
    }
}
