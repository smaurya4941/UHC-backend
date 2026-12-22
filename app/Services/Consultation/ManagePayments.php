<?php

namespace App\Services\Consultation;

use App\Enums\PaymentEventType;
use App\Enums\PaymentMethod;
use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\PaymentEvent;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Services\Notifications\NotificationIntents;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manual payments (FR-PAY): staff record money they received in person. Online (Razorpay) receipts are written by
 * Services\Payments\OnlinePayments into the same ledger.
 * The ledger is append-only. Everything runs under the appointment row lock, so two staff members
 * recording the same payment, or an admin reversing while another refunds, are serialized and only one wins.
 * Payment status never changes the appointment status, and the other way round.
 */
class ManagePayments
{
    public function __construct(private AppointmentPolicy $policy) {}

    /**
     * @param  array{amount_minor: int, method: string, reference?: ?string, note?: ?string, received_at?: ?string}  $in
     */
    public function record(User $actor, Appointment $appointment, array $in): PaymentEvent
    {
        return DB::transaction(function () use ($actor, $appointment, $in) {
            $a = $this->lock($appointment);
            $this->guard($actor, $a, 'record_payment');
            if ((int) $in['amount_minor'] !== (int) $a->fee_minor) {
                throw new ApiException(422, 'AMOUNT_MISMATCH', 'The amount must equal the consultation fee (full payment only).', ['amount_minor' => ['Enter the full fee: '.$a->fee_minor.' paise.']]);
            }
            $method = PaymentMethod::from($in['method']);
            $note = isset($in['note']) && trim((string) $in['note']) !== '' ? trim($in['note']) : null;
            if ($method === PaymentMethod::Other && $note === null) {
                throw ValidationException::withMessages(['note' => 'Describe how the payment was received.']);
            }
            $now = CarbonImmutable::now();
            $receivedAt = isset($in['received_at']) ? CarbonImmutable::parse($in['received_at'])->utc() : $now;
            if ($receivedAt->gt($now->addMinutes(5))) {
                throw ValidationException::withMessages(['received_at' => 'The received time cannot be in the future.']);
            }
            $event = PaymentEvent::create([
                'appointment_id' => $a->id, 'type' => PaymentEventType::Received->value, 'amount_minor' => $a->fee_minor,
                'method' => $method->value, 'reference' => $in['reference'] ?? null, 'note' => $note, 'received_at' => $receivedAt,
                'recorded_by' => $actor->id,
            ]);
            Audit::record('payment.recorded', $a, null, ['amount_minor' => $a->fee_minor, 'method' => $method->value, 'reference' => $a->reference], null, $actor->id);
            NotificationIntents::add('payment.recorded', [$a->patient->user_id], $a, null, $actor->id);

            return $event;
        });
    }

    /** Admin only. `$type` is Reversed (recorded by mistake) or Refunded (money returned). Each receipt is consumed once. */
    public function correct(User $actor, PaymentEvent $receipt, PaymentEventType $type, string $reason): PaymentEvent
    {
        return DB::transaction(function () use ($actor, $receipt, $type, $reason) {
            $a = $this->lock(Appointment::findOrFail($receipt->appointment_id));
            $this->guard($actor, $a, $type === PaymentEventType::Reversed ? 'reverse_payment' : 'refund_payment');
            $latest = $a->paymentEvents->last();
            // Only the receipt that currently makes the appointment "paid" may be corrected, and only once.
            if (! $latest || $latest->id !== $receipt->id || $latest->type !== PaymentEventType::Received) {
                throw new ApiException(409, 'PAYMENT_NOT_PAID', AppointmentPolicy::message('PAYMENT_NOT_PAID'));
            }
            $event = PaymentEvent::create([
                'appointment_id' => $a->id, 'type' => $type->value, 'amount_minor' => $receipt->amount_minor,
                'prior_event_id' => $receipt->id, 'reason' => trim($reason), 'recorded_by' => $actor->id,
            ]);
            Audit::record('payment.'.$type->value, $a, ['status' => 'paid'], ['status' => $type->value, 'amount_minor' => $receipt->amount_minor, 'reference' => $a->reference], $reason, $actor->id);
            NotificationIntents::add('payment.'.$type->value, [$a->patient->user_id], $a, null, $actor->id);

            return $event;
        });
    }

    private function lock(Appointment $appointment): Appointment
    {
        $a = Appointment::with(['patient', 'doctor'])->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
        $a->load('paymentEvents'); // read after the lock: this is the state the decision is based on

        return $a;
    }

    private function guard(User $actor, Appointment $a, string $action): void
    {
        if ($code = $this->policy->block($actor, $a, $action, CarbonImmutable::now())) {
            throw new ApiException(AppointmentPolicy::status($code), $code, AppointmentPolicy::message($code));
        }
    }
}
