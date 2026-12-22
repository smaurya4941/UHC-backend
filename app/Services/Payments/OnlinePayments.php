<?php

namespace App\Services\Payments;

use App\Enums\AppointmentStatus;
use App\Enums\ConsultationMode;
use App\Enums\PaymentEventType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentOrderStatus;
use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\ConsultationRoom;
use App\Models\DoctorProfile;
use App\Models\PatientProfile;
use App\Models\PaymentEvent;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Services\Appointments\AppointmentEvents;
use App\Services\Notifications\NotificationIntents;
use App\Services\Rentals\ClinicLock;
use App\Support\Audit;
use App\Support\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Prepaid booking through Razorpay (22 December 2026, owner decision).
 *
 *  1. BookAppointment creates the appointment as `awaiting_payment`: the slot is held until `expires_at`.
 *  2. checkout() opens a Razorpay order for the fee (or reuses the open one) and returns what Checkout needs.
 *  3. The patient pays in the Razorpay window. The browser sends the result to verifyCheckout(), and Razorpay
 *     also calls the webhook. Both end in settle(), which never trusts the browser: it checks the signature,
 *     then asks Razorpay for the payment and checks order, amount, currency and status (captures if needed).
 *  4. finalize() writes the receipt into the ledger and turns the hold into a request for the doctor
 *     (`pending_confirmation`, `requested_at`), under the booking lock order doctor → room → clinic → patient →
 *     appointment. It is idempotent: the unique gateway_payment_id means one payment is recorded once, whichever
 *     of the browser and the webhook arrives first.
 *
 * Edge cases, all kept and flagged for the admin (no refund module yet; refunds are done in the Razorpay dashboard):
 *  - paid after the hold ended: accepted if the time is still free (within the late grace), otherwise the
 *    appointment stays expired and the payment is flagged "paid, not booked";
 *  - paid for a hold the patient cancelled: recorded and flagged;
 *  - a second payment for an already paid appointment: kept on the order as `duplicate` and flagged.
 */
class OnlinePayments
{
    public const CURRENCY = 'INR';

    /** Unpaid holds one patient may have open at once (stops one account from holding many slots). */
    public const MAX_OPEN_HOLDS = 3;

    public function __construct(
        private RazorpayGateway $gateway,
        private AppointmentPolicy $policy,
        private AppointmentEvents $events,
    ) {}

    /** Does this new booking have to be paid online first? */
    public function required(bool $assisted, int $feeMinor): bool
    {
        return (bool) config('uhc.prepaid_booking') && ! $assisted && $feeMinor > 0;
    }

    public function available(): bool
    {
        return $this->gateway->isConfigured();
    }

    /**
     * Opens (or reuses) the Razorpay order for an unpaid hold and returns the Checkout options.
     * The appointment row is locked while the order is created, so two clicks cannot open two orders.
     *
     * @return array<string, mixed>
     */
    public function checkout(User $actor, Appointment $appointment): array
    {
        [$a, $order] = DB::transaction(function () use ($actor, $appointment) {
            $a = Appointment::with(['patient.user', 'doctor'])->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            $this->guard($actor, $a, 'pay');
            // A failed attempt leaves the order payable, so it is reused too (Razorpay allows retries on one order).
            $order = PaymentOrder::where('appointment_id', $a->id)
                ->whereIn('status', [PaymentOrderStatus::Created->value, PaymentOrderStatus::Failed->value])
                ->where('amount_minor', $a->fee_minor)->orderByDesc('id')->first();
            if (! $order) {
                $entity = $this->gateway->createOrder($a->fee_minor, self::CURRENCY, $a->reference, ['appointment' => $a->reference]);
                if (! is_string($entity['id'] ?? null) || (int) ($entity['amount'] ?? 0) !== $a->fee_minor) {
                    Log::error('Razorpay order response not understood', ['appointment' => $a->reference]);
                    throw new ApiException(502, 'PAYMENT_GATEWAY_ERROR', 'We could not start the payment. Please try again in a moment.');
                }
                $order = PaymentOrder::create([
                    'appointment_id' => $a->id,
                    'gateway' => RazorpayGateway::NAME,
                    'gateway_order_id' => $entity['id'],
                    'amount_minor' => $a->fee_minor,
                    'currency' => self::CURRENCY,
                    'status' => PaymentOrderStatus::Created,
                    'created_by' => $actor->id,
                ]);
                Audit::record('payment.order_created', $a, null, ['order' => $order->gateway_order_id, 'amount_minor' => $a->fee_minor, 'reference' => $a->reference], null, $actor->id);
            }

            return [$a, $order];
        });

        $patient = $a->patient;
        $secondsLeft = max(60, (int) CarbonImmutable::now()->diffInSeconds($a->expires_at, false));

        return [
            'key_id' => $this->gateway->keyId(),
            'order_id' => $order->gateway_order_id,
            'amount_minor' => $order->amount_minor,
            'currency' => $order->currency,
            'merchant_name' => (string) config('services.razorpay.merchant_name'),
            'description' => 'Consultation '.$a->reference.' with '.$a->doctor->legal_name,
            'theme_color' => (string) config('services.razorpay.theme_color'),
            'prefill' => ['name' => $patient->displayName(), 'email' => $patient->contactEmail(), 'contact' => $patient->contactPhone()],
            'hold_expires_at' => $a->expires_at->toIso8601String(),
            // Checkout closes itself when the hold ends, so nobody pays for a slot that was already released.
            'timeout_seconds' => $secondsLeft,
        ];
    }

    /**
     * What the browser received from Checkout. The signature proves Razorpay produced these ids for our order;
     * settle() then checks the payment itself with Razorpay.
     *
     * @param  array{razorpay_order_id: string, razorpay_payment_id: string, razorpay_signature: string}  $in
     */
    public function verifyCheckout(User $actor, Appointment $appointment, array $in): Appointment
    {
        if (! $this->policy->isOwner($actor, $appointment)) {
            throw new ApiException(403, 'FORBIDDEN', 'Only the patient who booked can complete this payment.');
        }
        if (! $this->gateway->checkoutSignatureValid($in['razorpay_order_id'], $in['razorpay_payment_id'], $in['razorpay_signature'])) {
            Audit::record('payment.signature_invalid', $appointment, null, ['reference' => $appointment->reference], null, $actor->id);
            throw new ApiException(422, 'PAYMENT_SIGNATURE_INVALID', 'We could not verify this payment. If money was taken, it will be confirmed automatically within a few minutes.');
        }
        $order = PaymentOrder::where('gateway_order_id', $in['razorpay_order_id'])->where('appointment_id', $appointment->id)->first();
        if (! $order) {
            throw new ApiException(422, 'PAYMENT_ORDER_UNKNOWN', 'This payment does not belong to this appointment.');
        }
        $this->settle($order, $in['razorpay_payment_id']);

        return $appointment->fresh();
    }

    /**
     * Razorpay webhook. The raw body is verified against the webhook secret; every delivery is stored once by its
     * event id, so a retried delivery is not processed twice. Transient failures are re-thrown (Razorpay retries
     * on a non-2xx answer); business mismatches are recorded and acknowledged (a retry would not help).
     *
     * @return string processed | ignored | duplicate | failed
     */
    public function handleWebhook(string $rawBody, ?string $signature, ?string $eventId): string
    {
        if (! $this->gateway->webhookSignatureValid($rawBody, $signature)) {
            throw new ApiException(400, 'INVALID_SIGNATURE', 'Webhook signature mismatch.');
        }
        $body = json_decode($rawBody, true);
        if (! is_array($body) || ! is_string($body['event'] ?? null)) {
            throw new ApiException(400, 'INVALID_PAYLOAD', 'Webhook payload not understood.');
        }
        $event = $body['event'];
        $payment = $body['payload']['payment']['entity'] ?? null;
        $orderId = is_array($payment) ? ($payment['order_id'] ?? null) : null;
        $orderId ??= $body['payload']['order']['entity']['id'] ?? null;
        $paymentId = is_array($payment) ? ($payment['id'] ?? null) : null;
        $eventId = $eventId !== null && $eventId !== '' ? mb_substr($eventId, 0, 60) : 'sha:'.substr(hash('sha256', $rawBody), 0, 56);

        $row = $this->webhookRow($eventId, $event, $orderId, $paymentId);
        if ($row === null) {
            return 'duplicate';
        }

        $order = is_string($orderId) ? PaymentOrder::where('gateway_order_id', $orderId)->first() : null;
        if (! $order || ! is_string($paymentId)) {
            $this->markWebhook($row, 'ignored', $order ? 'No payment in the event.' : 'Order not created by this site.');

            return 'ignored';
        }

        try {
            match ($event) {
                'payment.authorized', 'payment.captured', 'order.paid' => $this->settle($order, $paymentId),
                'payment.failed' => $this->recordFailure($order, $payment),
                default => null,
            };
        } catch (ApiException $e) {
            // Gateway outage or a temporary lock problem: let Razorpay deliver again later.
            if ($e->status >= 500) {
                $this->markWebhook($row, 'failed', $e->errorCode);
                throw $e;
            }
            // payment.failed after a success, a still-processing payment, a mismatch: nothing to retry.
            $this->markWebhook($row, 'failed', $e->errorCode.': '.$e->getMessage());

            return 'failed';
        }
        $known = in_array($event, ['payment.authorized', 'payment.captured', 'order.paid', 'payment.failed'], true);
        $this->markWebhook($row, $known ? 'processed' : 'ignored', $known ? null : 'Event not used.');

        return $known ? 'processed' : 'ignored';
    }

    /**
     * Checks one payment with Razorpay and, if it is captured and matches the order, records it.
     * Safe to call twice for one payment (browser and webhook).
     */
    public function settle(PaymentOrder $order, string $paymentId): void
    {
        if (PaymentEvent::where('gateway_payment_id', $paymentId)->exists()
            || ($order->status === PaymentOrderStatus::Paid && $order->gateway_payment_id === $paymentId)) {
            return; // already recorded
        }
        $payment = $this->gateway->fetchPayment($paymentId);
        $this->assertMatches($order, $payment);

        $status = (string) ($payment['status'] ?? '');
        if ($status === 'authorized') {
            // Accounts without auto-capture: capture now, or Razorpay returns the money to the patient after a few days.
            try {
                $payment = $this->gateway->capture($paymentId, $order->amount_minor, $order->currency);
            } catch (ApiException $e) {
                if ($e->errorCode !== 'PAYMENT_GATEWAY_REJECTED') {
                    throw $e;
                }
                $payment = $this->gateway->fetchPayment($paymentId); // someone else captured it first
            }
            $this->assertMatches($order, $payment);
            $status = (string) ($payment['status'] ?? '');
        }
        if ($status === 'failed') {
            $this->recordFailure($order, $payment);
            throw new ApiException(409, 'PAYMENT_FAILED', 'The payment did not go through. No money was taken, or it will be returned by your bank. Please try again.');
        }
        if ($status !== 'captured') {
            throw new ApiException(409, 'PAYMENT_PROCESSING', 'Your payment is still being processed. This page will update as soon as the bank confirms it.');
        }

        $this->finalize($order, $payment);
    }

    /** @param array<string, mixed> $payment a captured payment entity that matches the order */
    private function finalize(PaymentOrder $order, array $payment): void
    {
        $paymentId = (string) $payment['id'];
        $paidAt = isset($payment['created_at']) && is_numeric($payment['created_at'])
            ? CarbonImmutable::createFromTimestampUTC((int) $payment['created_at']) : CarbonImmutable::now();
        $method = mb_substr((string) ($payment['method'] ?? ''), 0, 30) ?: null;

        try {
            Transaction::run(function () use ($order, $paymentId, $paidAt, $method) {
                // Booking lock order: doctor → room → clinic → patient → appointment, then the order row.
                $ids = Appointment::whereKey($order->appointment_id)->firstOrFail(['id', 'doctor_id', 'patient_id', 'consultation_room_id']);
                $doctor = DoctorProfile::whereKey($ids->doctor_id)->lockForUpdate()->firstOrFail();
                $room = $ids->consultation_room_id ? ConsultationRoom::whereKey($ids->consultation_room_id)->lockForUpdate()->first() : null;
                ClinicLock::lockLinked($room?->id);
                PatientProfile::whereKey($ids->patient_id)->lockForUpdate()->first();
                $a = Appointment::with('patient')->whereKey($ids->id)->lockForUpdate()->firstOrFail();
                $a->setRelation('doctor', $doctor);
                $o = PaymentOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
                if (PaymentEvent::where('gateway_payment_id', $paymentId)->exists()) {
                    return; // the other path (browser or webhook) won the race
                }
                $now = CarbonImmutable::now();
                $orderUpdate = ['status' => PaymentOrderStatus::Paid, 'gateway_payment_id' => $paymentId, 'payment_method' => $method, 'paid_at' => $paidAt];

                $a->load('paymentEvents');
                if ($a->currentReceipt() !== null) {
                    // Money arrived twice for one appointment: keep it visible for a manual refund.
                    $o->update($orderUpdate + ['duplicate' => true]);
                    $this->attention($a, 'payment.duplicate_online', ['payment' => $paymentId, 'amount_minor' => $o->amount_minor]);

                    return;
                }

                PaymentEvent::create([
                    'appointment_id' => $a->id,
                    'type' => PaymentEventType::Received->value,
                    'amount_minor' => $o->amount_minor,
                    'method' => PaymentMethod::Razorpay->value,
                    'gateway' => RazorpayGateway::NAME,
                    'gateway_payment_id' => $paymentId,
                    'gateway_order_id' => $o->gateway_order_id,
                    'reference' => $paymentId,
                    'note' => $method ? 'Online ('.$method.')' : 'Online',
                    'received_at' => $paidAt,
                    'recorded_by' => null,
                ]);
                $o->update($orderUpdate);
                Audit::record('payment.received_online', $a, null, ['amount_minor' => $o->amount_minor, 'payment' => $paymentId, 'reference' => $a->reference], null, null);
                NotificationIntents::add('payment.received_online', [$a->patient->user_id], $a);

                if ($a->status !== AppointmentStatus::AwaitingPayment) {
                    // The patient cancelled the hold, or it was closed, while the payment was on its way.
                    $this->attention($a, 'payment.received_unbooked', ['payment' => $paymentId, 'status' => $a->status->value]);

                    return;
                }
                $graceEnd = $a->expires_at->copy()->addMinutes((int) config('uhc.payment_late_grace_minutes', 60));
                $inTime = $now->lt($a->expires_at) || ($now->lt($graceEnd) && $this->stillFree($a, $now));
                if ($inTime) {
                    $a->status = AppointmentStatus::PendingConfirmation;
                    $a->expires_at = null;
                    $a->requested_at = $now;
                    $a->save();
                    // History + audit + "new request" for the doctor and the patient.
                    $this->events->record($a, 'requested', AppointmentStatus::AwaitingPayment, null, 'Paid online.');
                } else {
                    $a->status = AppointmentStatus::Expired;
                    $a->status_reason = 'The payment arrived after the time was released.';
                    $a->save();
                    $this->events->record($a, 'payment_window_expired', AppointmentStatus::AwaitingPayment, null, 'Paid after the hold ended; the time was no longer available.');
                    $this->attention($a, 'payment.received_unbooked', ['payment' => $paymentId, 'status' => 'expired']);
                }
            });
        } catch (QueryException $e) {
            // Unique gateway_payment_id: the other path recorded it a moment earlier. Anything else is a real error.
            if (! PaymentEvent::where('gateway_payment_id', $paymentId)->exists()) {
                throw $e;
            }
        }
    }

    /** A late payment may still book the slot if nobody took it after the hold ended. */
    private function stillFree(Appointment $a, CarbonImmutable $now): bool
    {
        $inClinic = $a->mode === ConsultationMode::InClinic->value && $a->consultation_room_id;
        $clash = Appointment::holding($now)->whereKeyNot($a->id)->overlapping($a->starts_at, $a->ends_at)
            ->where(fn ($q) => $q->where('doctor_id', $a->doctor_id)->orWhere('patient_id', $a->patient_id)
                ->when($inClinic, fn ($q) => $q->orWhere(fn ($q) => $q->where('mode', ConsultationMode::InClinic->value)->where('consultation_room_id', $a->consultation_room_id))))
            ->exists();

        return ! $clash && $a->starts_at->gt($now);
    }

    /** @param array<string, mixed>|null $payment */
    private function recordFailure(PaymentOrder $order, ?array $payment): void
    {
        DB::transaction(function () use ($order, $payment) {
            $o = PaymentOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($o->status === PaymentOrderStatus::Paid) {
                return; // a later attempt succeeded; an old failure must not undo it
            }
            $o->update([
                'status' => PaymentOrderStatus::Failed,
                'failed_attempts' => $o->failed_attempts + 1,
                'gateway_payment_id' => is_string($payment['id'] ?? null) ? $payment['id'] : $o->gateway_payment_id,
                'payment_method' => mb_substr((string) ($payment['method'] ?? ''), 0, 30) ?: $o->payment_method,
                'failure_code' => mb_substr((string) ($payment['error_code'] ?? ''), 0, 60) ?: null,
                'failure_reason' => mb_substr((string) ($payment['error_description'] ?? ''), 0, 255) ?: null,
            ]);
        });
    }

    /** @param array<string, mixed> $payment */
    private function assertMatches(PaymentOrder $order, array $payment): void
    {
        $ok = ($payment['order_id'] ?? null) === $order->gateway_order_id
            && (int) ($payment['amount'] ?? -1) === $order->amount_minor
            && strtoupper((string) ($payment['currency'] ?? '')) === $order->currency;
        if (! $ok) {
            Log::error('Razorpay payment does not match its order', ['order' => $order->gateway_order_id, 'payment' => $payment['id'] ?? null]);
            Audit::record('payment.mismatch', $order->appointment, null, ['order' => $order->gateway_order_id, 'payment' => $payment['id'] ?? null], null, null);
            throw new ApiException(422, 'PAYMENT_MISMATCH', 'This payment does not match the booking. Please contact the clinic.');
        }
    }

    /** Admin attention: audited and sent to reception/admin. No refund module yet: they refund from the Razorpay dashboard. */
    private function attention(Appointment $a, string $action, array $after): void
    {
        Audit::record($action, $a, null, $after + ['reference' => $a->reference], null, null);
        NotificationIntents::add('payment.needs_attention', NotificationIntents::staffIds(), $a);
    }

    private function guard(User $actor, Appointment $a, string $action): void
    {
        if ($code = $this->policy->block($actor, $a, $action, CarbonImmutable::now())) {
            throw new ApiException(AppointmentPolicy::status($code), $code, AppointmentPolicy::message($code));
        }
    }

    /** Stores the delivery once. Returns null when it was already handled (a retry of a processed event). */
    private function webhookRow(string $eventId, string $event, mixed $orderId, mixed $paymentId): ?object
    {
        $now = CarbonImmutable::now();
        try {
            $id = DB::table('payment_webhook_events')->insertGetId([
                'gateway' => RazorpayGateway::NAME, 'event_id' => $eventId, 'event' => mb_substr($event, 0, 60),
                'gateway_order_id' => is_string($orderId) ? mb_substr($orderId, 0, 40) : null,
                'gateway_payment_id' => is_string($paymentId) ? mb_substr($paymentId, 0, 40) : null,
                'status' => 'received', 'received_at' => $now,
            ]);

            return (object) ['id' => $id];
        } catch (QueryException $e) {
            $existing = DB::table('payment_webhook_events')->where('gateway', RazorpayGateway::NAME)->where('event_id', $eventId)->first();
            if (! $existing) {
                throw $e;
            }

            // Processed or ignored before: acknowledge. Failed or still "received" (crash mid-way): try again.
            return in_array($existing->status, ['processed', 'ignored'], true) ? null : $existing;
        }
    }

    private function markWebhook(object $row, string $status, ?string $error): void
    {
        try {
            DB::table('payment_webhook_events')->where('id', $row->id)->update([
                'status' => $status, 'error' => $error !== null ? mb_substr($error, 0, 255) : null, 'processed_at' => CarbonImmutable::now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Could not update webhook row', ['id' => $row->id, 'error' => $e->getMessage()]);
        }
    }
}
