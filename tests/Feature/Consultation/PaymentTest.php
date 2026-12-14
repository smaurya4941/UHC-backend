<?php

namespace Tests\Feature\Consultation;

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\PaymentEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use ConsultsOnline, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepare();
    }

    public function test_reception_records_a_full_payment_once(): void
    {
        $patient = $this->patient();
        $ref = $this->confirmed($patient, $this->doctor);
        $this->sign($this->receptionist());
        $this->getJson('/api/v1/appointments/'.$ref.'/payments')->assertOk()->assertJsonPath('data.status', 'unpaid')->assertJsonPath('data.allowed_actions', ['record_payment']);

        $this->pay($ref, ['amount_minor' => 39999])->assertErrorCode('AMOUNT_MISMATCH', 422);
        $this->pay($ref, ['method' => 'other'])->assertFieldErrors('note');
        $this->pay($ref, ['method' => 'bitcoin'])->assertFieldErrors('method');
        $this->pay($ref, ['received_at' => '2030-01-01T00:00:00Z'])->assertFieldErrors('received_at');
        $this->pay($ref)->assertCreated()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.events.0.type', 'received')
            ->assertJsonPath('data.events.0.amount_minor', 40000);
        $this->pay($ref)->assertErrorCode('PAYMENT_ALREADY_RECORDED', 409);
        $this->assertSame(1, PaymentEvent::count());
        $this->getJson('/api/v1/appointments/'.$ref)->assertJsonPath('data.payment_status', 'paid');
        $this->assertTrue(AuditLog::where('action', 'payment.recorded')->exists());

        // The patient and the doctor see the status, never the ledger, and cannot write.
        foreach ([$patient, $this->doctor->user] as $user) {
            $this->sign($user);
            $this->getJson('/api/v1/appointments/'.$ref.'/payments')->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonMissingPath('data.events');
            $this->pay($ref)->assertForbidden();
        }
        $this->sign($this->patient());
        $this->getJson('/api/v1/appointments/'.$ref.'/payments')->assertErrorCode('NOT_FOUND', 404);
    }

    public function test_a_retry_with_the_same_key_replays_and_a_missing_key_is_refused(): void
    {
        $ref = $this->confirmed($this->patient(), $this->doctor);
        $this->sign($this->receptionist());
        $this->postJson('/api/v1/appointments/'.$ref.'/payments', ['amount_minor' => 40000, 'method' => 'cash'])->assertErrorCode('IDEMPOTENCY_KEY_REQUIRED', 428);

        $first = $this->pay($ref, key: 'pay-key-0001')->assertCreated();
        $again = $this->pay($ref, key: 'pay-key-0001')->assertStatus(201);
        $this->assertSame($first->json('data.events.0.id'), $again->json('data.events.0.id'));
        $this->assertSame(1, PaymentEvent::count());
        $this->pay($ref, ['method' => 'upi'], 'pay-key-0001')->assertErrorCode('IDEMPOTENCY_KEY_REUSED', 409);
    }

    public function test_payment_is_independent_of_the_appointment_status(): void
    {
        $ref = $this->confirmed($this->patient(), $this->doctor);
        $this->sign($this->receptionist());
        $this->pay($ref)->assertCreated();
        $this->act($ref, 'cancel', ['reason' => 'Patient asked'])->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.payment_status', 'paid');
        $this->assertSame('paid', Appointment::where('reference', $ref)->first()->paymentStatus()->value); // cancelling does not refund

        $other = $this->confirmed($this->patient(), $this->doctor, self::MON_1020);
        $this->startConsultation($other);
        $this->act($other, 'complete')->assertOk()->assertJsonPath('data.payment_status', 'unpaid'); // completing does not mark paid
    }

    public function test_no_fee_means_no_payment_and_pending_appointments_cannot_be_paid(): void
    {
        $free = $this->confirmed($this->patient(), $this->doctor);
        Appointment::where('reference', $free)->update(['fee_minor' => 0]);
        $this->sign($this->receptionist());
        $this->getJson('/api/v1/appointments/'.$free.'/payments')->assertJsonPath('data.status', 'not_required');
        $this->pay($free)->assertErrorCode('PAYMENT_NOT_REQUIRED', 409);

        $pending = $this->booked($this->patient(), $this->doctor, self::MON_11);
        $this->sign($this->receptionist());
        $this->pay($pending)->assertErrorCode('INVALID_TRANSITION', 409);
    }

    public function test_only_an_admin_with_the_password_can_reverse_and_each_receipt_only_once(): void
    {
        $ref = $this->confirmed($this->patient(), $this->doctor);
        $desk = $this->sign($this->receptionist());
        $receipt = $this->pay($ref)->assertCreated()->json('data.events.0.id');
        $this->correct($receipt, 'reverse')->assertForbidden();
        $this->correct($receipt, 'refund')->assertForbidden();

        $this->sign($this->admin());
        $this->correct($receipt, 'reverse', ['password' => 'wrong-password'])->assertErrorCode('REAUTH_FAILED', 403);
        $this->correct($receipt, 'reverse', ['reason' => 'x'])->assertFieldErrors('reason');
        $this->correct($receipt, 'reverse')->assertOk()->assertJsonPath('data.status', 'reversed')->assertJsonPath('data.events.0.type', 'reversed');
        $this->correct($receipt, 'reverse')->assertErrorCode('PAYMENT_NOT_PAID', 409);
        $this->correct($receipt, 'refund')->assertErrorCode('PAYMENT_NOT_PAID', 409);
        $this->correct(999999, 'refund')->assertErrorCode('NOT_FOUND', 404);

        // After a reversal a new receipt may be recorded, and that one can be refunded exactly once.
        $this->sign($desk);
        $second = $this->pay($ref, ['method' => 'upi', 'reference' => 'DEMO-UPI-1'])->assertCreated()->assertJsonPath('data.status', 'paid')->json('data.events.0.id');
        $this->sign($this->admin());
        $this->correct($second, 'refund', key: 'refund-key-01')->assertOk()->assertJsonPath('data.status', 'refunded');
        $this->correct($second, 'refund', key: 'refund-key-01')->assertOk(); // replay of the same request
        $this->correct($second, 'refund', key: 'refund-key-02')->assertErrorCode('PAYMENT_NOT_PAID', 409);
        $this->assertSame(['received', 'reversed', 'received', 'refunded'], PaymentEvent::orderBy('id')->pluck('type')->map->value->all());
        $this->assertSame(4, PaymentEvent::count());
        $this->assertTrue(AuditLog::where('action', 'payment.refunded')->exists());
    }

    public function test_the_ledger_is_append_only(): void
    {
        $ref = $this->confirmed($this->patient(), $this->doctor);
        $this->sign($this->receptionist());
        $this->pay($ref)->assertCreated();
        $event = PaymentEvent::firstOrFail();
        $this->expectException(LogicException::class);
        $event->update(['amount_minor' => 1]);
    }

    public function test_the_database_refuses_a_second_correction_of_the_same_receipt(): void
    {
        $ref = $this->confirmed($this->patient(), $this->doctor);
        $staff = $this->sign($this->receptionist());
        $receipt = (int) $this->pay($ref)->json('data.events.0.id');
        $row = ['appointment_id' => PaymentEvent::find($receipt)->appointment_id, 'type' => 'refunded', 'amount_minor' => 40000, 'prior_event_id' => $receipt, 'reason' => 'x', 'recorded_by' => $staff->id];
        DB::table('payment_events')->insert($row);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('payment_events')->insert([...$row, 'type' => 'reversed']);
    }
}
