<?php

namespace Tests\Feature\Payments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\PaymentEvent;
use App\Models\PaymentOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Appointments\BooksAppointments;
use Tests\TestCase;

/**
 * Prepaid booking with Razorpay (22 Dec 2026). Razorpay is faked with Http::fake; signatures use the phpunit secrets.
 * Asha Vale, online, Monday 10:00 IST, fee ₹400 (40000 paise). "Now" is Monday 07:00 IST.
 */
class OnlinePaymentTest extends TestCase
{
    use BooksAppointments, RefreshDatabase;

    private const ORDER = 'order_TESTORDER0001';

    private const PAY = 'pay_TESTPAYMENT001';

    private DoctorProfile $doctor;

    protected function setUp(): void
    {
        parent::setUp();
        config(['uhc.mfa.enforce' => false, 'uhc.prepaid_booking' => true]);
        $this->at('2026-12-14 07:00');
        $this->doctor = $this->seedDoctors();
    }

    /** @param array<string, mixed> $payment overrides for the payment Razorpay returns */
    private function fakeRazorpay(array $payment = []): void
    {
        $entity = ['id' => self::PAY, 'entity' => 'payment', 'order_id' => self::ORDER, 'amount' => 40000, 'currency' => 'INR',
            'status' => 'captured', 'method' => 'upi', 'created_at' => now()->getTimestamp(), ...$payment];
        Http::fake([
            '*/v1/orders' => Http::response(['id' => self::ORDER, 'entity' => 'order', 'amount' => 40000, 'currency' => 'INR', 'status' => 'created']),
            '*/v1/payments/'.self::PAY.'/capture' => Http::response([...$entity, 'status' => 'captured']),
            '*/v1/payments/'.self::PAY => Http::response($entity),
        ]);
    }

    private function hold(User $patient, string $start = self::MON_10): string
    {
        $this->sign($patient);

        return $this->book($this->payload($this->doctor, $start))->assertCreated()
            ->assertJsonPath('data.status', 'awaiting_payment')->json('data.reference');
    }

    private function verify(string $ref, ?string $signature = null): TestResponse
    {
        return $this->postJson('/api/v1/appointments/'.$ref.'/payment/verify', [
            'razorpay_order_id' => self::ORDER,
            'razorpay_payment_id' => self::PAY,
            'razorpay_signature' => $signature ?? hash_hmac('sha256', self::ORDER.'|'.self::PAY, 'phpunit-key-secret'),
        ]);
    }

    private function webhook(string $event, array $payment, string $eventId = 'evt_1', ?string $signature = null): TestResponse
    {
        $body = json_encode(['entity' => 'event', 'event' => $event, 'payload' => ['payment' => ['entity' => $payment]]]);

        return $this->call('POST', '/api/v1/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $signature ?? hash_hmac('sha256', $body, 'phpunit-webhook-secret'),
            'HTTP_X_RAZORPAY_EVENT_ID' => $eventId,
        ], $body);
    }

    public function test_paid_booking_becomes_a_request_for_the_doctor(): void
    {
        $this->fakeRazorpay();
        $patient = $this->patient();
        $ref = $this->hold($patient);
        $this->getJson('/api/v1/appointments/'.$ref)->assertOk()
            ->assertJsonPath('data.expires_at', '2026-12-14T01:45:00+00:00')   // 15-minute hold
            ->assertJsonPath('data.requested_at', null)
            ->assertJsonPath('data.allowed_actions', ['cancel', 'pay']);
        $this->assertNotContains(self::MON_10, $this->slotStarts($this->doctor), 'the hold keeps the slot');

        // Unpaid: the doctor neither sees nor hears about it.
        $a = Appointment::where('reference', $ref)->firstOrFail();
        $this->assertDatabaseMissing('notification_intents', ['appointment_id' => $a->id, 'recipient_id' => $this->doctor->user_id]);
        $this->sign($this->doctor->user);
        $this->getJson('/api/v1/appointments/'.$ref)->assertErrorCode('NOT_FOUND', 404);
        $this->getJson('/api/v1/appointments?as=doctor')->assertJsonPath('meta.total', 0);

        $this->sign($patient);
        $checkout = $this->postJson('/api/v1/appointments/'.$ref.'/payment/order')->assertOk()
            ->assertJsonPath('data.order_id', self::ORDER)->assertJsonPath('data.amount_minor', 40000)
            ->assertJsonPath('data.key_id', 'rzp_test_phpunit')->assertJsonPath('data.currency', 'INR');
        $this->assertArrayNotHasKey('key_secret', $checkout->json('data'));
        // A second click reuses the open order.
        $this->postJson('/api/v1/appointments/'.$ref.'/payment/order')->assertOk()->assertJsonPath('data.order_id', self::ORDER);
        $this->assertSame(1, PaymentOrder::count());

        $this->verify($ref)->assertOk()
            ->assertJsonPath('data.status', 'pending_confirmation')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.payment.online', true)
            ->assertJsonPath('data.payment.payment_id', self::PAY)
            ->assertJsonPath('data.expires_at', null);
        $this->verify($ref)->assertOk(); // the same payment again: recorded once
        $this->assertSame(1, PaymentEvent::where('gateway_payment_id', self::PAY)->count());
        $this->assertDatabaseHas('payment_orders', ['gateway_order_id' => self::ORDER, 'status' => 'paid', 'payment_method' => 'upi']);
        $this->assertDatabaseHas('notification_intents', ['appointment_id' => $a->id, 'recipient_id' => $this->doctor->user_id, 'event' => 'appointment.requested']);
        $this->assertDatabaseHas('notification_intents', ['appointment_id' => $a->id, 'recipient_id' => $patient->id, 'event' => 'payment.received_online']);

        // Now it is a request: the doctor sees it and may accept it, whenever that is.
        $this->at('2026-12-14 09:50');
        $this->artisan('uhc:expire-bookings')->assertSuccessful();
        $this->sign($this->doctor->user);
        $this->getJson('/api/v1/appointments?as=doctor&status=pending_confirmation')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/payments?as=doctor')->assertOk()->assertJsonPath('summary.received_minor', 40000)->assertJsonPath('data.0.appointment.reference', $ref);
        $this->act($ref, 'confirm')->assertOk()->assertJsonPath('data.status', 'confirmed');
    }

    public function test_checkout_values_are_never_trusted(): void
    {
        $this->fakeRazorpay();
        $ref = $this->hold($this->patient());
        $this->postJson('/api/v1/appointments/'.$ref.'/payment/order')->assertOk();

        $this->verify($ref, str_repeat('a', 64))->assertErrorCode('PAYMENT_SIGNATURE_INVALID', 422);
        $this->verify($ref, 'not-a-signature')->assertFieldErrors('razorpay_signature');
        $this->assertSame(AppointmentStatus::AwaitingPayment, Appointment::where('reference', $ref)->value('status'));

        // Another patient cannot pay or verify someone else's booking (it does not exist for them).
        $this->sign($this->patient());
        $this->postJson('/api/v1/appointments/'.$ref.'/payment/order')->assertErrorCode('NOT_FOUND', 404);
    }

    public function test_a_signed_payment_that_razorpay_reports_differently_is_refused(): void
    {
        // Signed correctly, but Razorpay says the amount was different: the server's own check wins.
        $this->fakeRazorpay(['amount' => 100]);
        $ref = $this->hold($this->patient());
        $this->postJson('/api/v1/appointments/'.$ref.'/payment/order')->assertOk();
        $this->verify($ref)->assertErrorCode('PAYMENT_MISMATCH', 422);
        $this->assertSame(0, PaymentEvent::count());
        $this->assertSame(AppointmentStatus::AwaitingPayment, Appointment::where('reference', $ref)->value('status'));
    }

    public function test_an_authorized_payment_is_captured_before_it_counts(): void
    {
        $this->fakeRazorpay(['status' => 'authorized']);
        $ref = $this->hold($this->patient());
        $this->postJson('/api/v1/appointments/'.$ref.'/payment/order')->assertOk();
        $this->verify($ref)->assertOk()->assertJsonPath('data.status', 'pending_confirmation');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/payments/'.self::PAY.'/capture') && $r['amount'] === 40000);
    }

    public function test_webhook_settles_a_payment_when_the_browser_never_came_back(): void
    {
        $this->fakeRazorpay();
        $ref = $this->hold($this->patient());
        $this->postJson('/api/v1/appointments/'.$ref.'/payment/order')->assertOk();
        $payment = ['id' => self::PAY, 'order_id' => self::ORDER, 'amount' => 40000, 'currency' => 'INR', 'status' => 'captured'];

        $this->webhook('payment.captured', $payment, signature: 'bad')->assertErrorCode('INVALID_SIGNATURE', 400);
        $this->webhook('payment.captured', $payment)->assertOk()->assertJsonPath('data.result', 'processed');
        $this->webhook('payment.captured', $payment)->assertOk()->assertJsonPath('data.result', 'duplicate');
        $this->webhook('order.paid', $payment, 'evt_2')->assertOk()->assertJsonPath('data.result', 'processed');
        $this->webhook('payment.captured', ['id' => 'pay_SOMEONEELSE01', 'order_id' => 'order_NOTOURS00001', 'amount' => 1, 'currency' => 'INR'], 'evt_3')
            ->assertOk()->assertJsonPath('data.result', 'ignored');

        $this->assertSame(AppointmentStatus::PendingConfirmation, Appointment::where('reference', $ref)->value('status'));
        $this->assertSame(1, PaymentEvent::count());
        $this->assertDatabaseHas('payment_webhook_events', ['event_id' => 'evt_1', 'status' => 'processed']);
    }

    public function test_unpaid_hold_frees_the_slot_and_a_late_payment_for_a_taken_slot_is_flagged(): void
    {
        $this->fakeRazorpay();
        $ref = $this->hold($this->patient());
        $this->postJson('/api/v1/appointments/'.$ref.'/payment/order')->assertOk();

        // The hold ended: the slot is free again and someone else books it.
        $this->at('2026-12-14 07:16');
        $this->getJson('/api/v1/appointments/'.$ref)->assertJsonPath('data.status', 'expired')->assertJsonPath('data.blocked_reason.pay', 'BOOKING_EXPIRED');
        $this->assertContains(self::MON_10, $this->slotStarts($this->doctor));
        config(['uhc.prepaid_booking' => false]);
        $this->booked($this->patient(), $this->doctor);
        config(['uhc.prepaid_booking' => true]);

        // The first patient's bank confirms late: money recorded, booking not made, admin alerted.
        $this->webhook('payment.captured', ['id' => self::PAY, 'order_id' => self::ORDER, 'amount' => 40000, 'currency' => 'INR'])->assertOk();
        $a = Appointment::where('reference', $ref)->firstOrFail();
        $this->assertSame('expired', $a->status->value);
        $this->assertSame('paid', $a->paymentStatus()->value);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.received_unbooked', 'entity_id' => (string) $a->id]);

        $admin = User::factory()->admin()->withMfa()->create();
        $this->sign($admin);
        $this->getJson('/api/v1/payments?attention=1')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.attention', 'refund_due')->assertJsonPath('summary.needs_attention', 1);
        // No refund module yet: an online payment cannot be reversed or refunded here.
        $this->getJson('/api/v1/appointments/'.$ref.'/payments')->assertJsonPath('data.blocked_reason.refund_payment', 'ONLINE_PAYMENT_LOCKED');
        $this->getJson('/api/v1/admin/payment-orders')->assertOk()->assertJsonPath('summary.paid', 1);
    }

    public function test_late_payment_within_grace_still_books_a_free_slot_and_the_job_closes_old_holds(): void
    {
        $this->fakeRazorpay();
        $patient = $this->patient();
        $ref = $this->hold($patient);
        $this->postJson('/api/v1/appointments/'.$ref.'/payment/order')->assertOk();
        $other = $this->hold($patient, self::MON_11);

        $this->at('2026-12-14 07:40');     // hold ended at 07:15; grace runs to 08:15; nobody took 10:00
        $this->webhook('payment.captured', ['id' => self::PAY, 'order_id' => self::ORDER, 'amount' => 40000, 'currency' => 'INR'])->assertOk();
        $this->assertSame(AppointmentStatus::PendingConfirmation, Appointment::where('reference', $ref)->value('status'));

        $this->at('2026-12-14 08:16');
        $this->artisan('uhc:expire-bookings')->assertSuccessful();
        $closed = Appointment::where('reference', $other)->firstOrFail();
        $this->assertSame('expired', $closed->status->value);
        $this->assertDatabaseHas('appointment_history', ['appointment_id' => $closed->id, 'event' => 'payment_window_expired']);
        $this->assertDatabaseMissing('notification_intents', ['appointment_id' => $closed->id, 'recipient_id' => $this->doctor->user_id]);
        // An unpaid lapsed hold is hidden from the patient's list; the paid one stays.
        $this->sign($patient);
        $this->getJson('/api/v1/appointments?as=patient')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.reference', $ref);
    }

    public function test_limits_and_free_or_assisted_bookings_skip_payment(): void
    {
        $patient = $this->patient();
        $this->hold($patient, self::MON_10);
        $this->hold($patient, self::MON_11);
        $this->hold($patient, '2026-12-14T06:30:00+00:00');
        $this->book($this->payload($this->doctor, '2026-12-14T07:10:00+00:00'))->assertErrorCode('TOO_MANY_UNPAID_BOOKINGS', 409);

        // The patient may release a hold.
        $ref = Appointment::where('status', 'awaiting_payment')->value('reference');
        $this->act($ref, 'cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');

        // Without keys the prepaid flow refuses to start (instead of creating holds nobody can pay).
        config(['services.razorpay.key_id' => null]);
        $this->book($this->payload($this->doctor, '2026-12-15T04:30:00+00:00'))->assertErrorCode('PAYMENTS_UNAVAILABLE', 503);
    }

    public function test_patient_and_staff_payment_lists(): void
    {
        $this->fakeRazorpay();
        $patient = $this->patient();
        $ref = $this->hold($patient);
        $this->postJson('/api/v1/appointments/'.$ref.'/payment/order')->assertOk();
        $this->verify($ref)->assertOk();

        $this->getJson('/api/v1/payments')->assertOk()->assertJsonPath('meta.as', 'patient')->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.payment_id', self::PAY)->assertJsonPath('data.0.appointment.patient', null);
        $this->getJson('/api/v1/payments?as=staff')->assertErrorCode('FORBIDDEN', 403);
        $this->getJson('/api/v1/admin/payment-orders')->assertErrorCode('FORBIDDEN', 403);

        $this->sign(User::factory()->receptionist()->withMfa()->create());
        $this->getJson('/api/v1/payments?as=staff')->assertErrorCode('FORBIDDEN', 403);

        $this->sign(User::factory()->admin()->withMfa()->create());
        $this->getJson('/api/v1/payments?q='.self::PAY)->assertOk()->assertJsonPath('meta.as', 'staff')->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.order_id', self::ORDER)->assertJsonPath('data.0.recorded_by', null)
            ->assertJsonPath('summary.online_minor', 40000);
        $this->getJson('/api/v1/payments?method=offline')->assertJsonPath('meta.total', 0);
        // Staff cannot type in an online payment by hand.
        $this->postJson('/api/v1/appointments/'.$ref.'/payments', ['amount_minor' => 40000, 'method' => 'razorpay'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertFieldErrors('method');
    }
}
