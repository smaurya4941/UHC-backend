<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentEventType;
use App\Exceptions\ApiException;
use App\Http\Requests\Consultation\CorrectPaymentRequest;
use App\Http\Requests\Consultation\RecordPaymentRequest;
use App\Models\Appointment;
use App\Models\PaymentEvent;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Services\Appointments\AppointmentLookup;
use App\Services\Consultation\ManagePayments;
use App\Support\Idempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/** Payments of one appointment (Phase 8; online receipts from 22 Dec 2026). Every POST needs an Idempotency-Key. Staff see the ledger; the patient and doctor see the status and how it was paid. */
class PaymentController
{
    public function __construct(private AppointmentLookup $lookup, private ManagePayments $payments, private Idempotency $idempotency, private AppointmentPolicy $policy) {}

    public function index(Request $r, string $reference): JsonResponse
    {
        return $this->render($r->user(), $this->lookup->forUser($r->user(), $reference));
    }

    public function store(RecordPaymentRequest $r, string $reference): JsonResponse
    {
        $user = $r->user();
        $a = $this->lookup->forUser($user, $reference);
        $this->idempotency->run($user, $r->header(Idempotency::HEADER), 'payments.record:'.$a->id, $r->validated(),
            fn () => $this->payments->record($user, $a, $r->validated()),
            fn (string $id) => PaymentEvent::where('appointment_id', $a->id)->findOrFail($id));

        return $this->render($user, $this->lookup->forUser($user, $reference), 201);
    }

    public function reverse(CorrectPaymentRequest $r, int $id): JsonResponse
    {
        return $this->correct($r, $id, PaymentEventType::Reversed);
    }

    public function refund(CorrectPaymentRequest $r, int $id): JsonResponse
    {
        return $this->correct($r, $id, PaymentEventType::Refunded);
    }

    private function correct(CorrectPaymentRequest $r, int $id, PaymentEventType $type): JsonResponse
    {
        $user = $r->user();
        $receipt = PaymentEvent::find($id);
        $a = $receipt ? Appointment::with(['doctor', 'patient.user'])->find($receipt->appointment_id) : null;
        if (! $receipt || ! $a || ! $this->policy->canView($user, $a)) {
            throw new ApiException(404, 'NOT_FOUND', 'Payment not found.');
        }
        // Money-changing corrections need the admin's password again (FR-PAY re-authentication).
        if (! Hash::check($r->validated('password'), $user->password)) {
            throw new ApiException(403, 'REAUTH_FAILED', 'Your password was not correct.', ['password' => ['Your password was not correct.']]);
        }
        $this->idempotency->run($user, $r->header(Idempotency::HEADER), 'payments.'.$type->value.':'.$receipt->id, ['reason' => $r->validated('reason')],
            fn () => $this->payments->correct($user, $receipt, $type, $r->validated('reason')),
            fn (string $eventId) => PaymentEvent::where('appointment_id', $a->id)->findOrFail($eventId));

        return $this->render($user, $this->lookup->forUser($user, $a->reference));
    }

    private function render(User $user, Appointment $a, int $status = 200): JsonResponse
    {
        $staff = $this->policy->isStaff($user);
        $a->loadMissing('paymentEvents.recorder');
        [$allowed, $blocked] = AppointmentPolicy::summarize(['record_payment', 'reverse_payment', 'refund_payment'], fn ($action) => $this->policy->block($user, $a, $action));
        $receipt = $a->currentReceipt();
        $data = ['status' => $a->paymentStatus()->value, 'fee_minor' => $a->fee_minor, 'allowed_actions' => $allowed, 'blocked_reason' => (object) $blocked,
            // How the current payment was made, for everyone who may see the status (no card data is ever stored).
            'paid' => $receipt ? ['method' => $receipt->method->value, 'online' => $receipt->isOnline(), 'payment_id' => $receipt->gateway_payment_id,
                'paid_at' => ($receipt->received_at ?? $receipt->created_at)->toIso8601String()] : null];
        if ($staff) {
            $data['events'] = $a->paymentEvents->map(fn (PaymentEvent $e) => [
                'id' => (string) $e->id, 'type' => $e->type->value, 'amount_minor' => $e->amount_minor, 'method' => $e->method?->value,
                'reference' => $e->reference, 'note' => $e->note, 'received_at' => $e->received_at?->toIso8601String(),
                'online' => $e->isOnline(), 'payment_id' => $e->gateway_payment_id, 'order_id' => $e->gateway_order_id,
                'prior_event_id' => $e->prior_event_id ? (string) $e->prior_event_id : null, 'reason' => $e->reason,
                'recorded_by' => $e->isOnline() ? 'Razorpay' : $e->recorder?->name, 'created_at' => $e->created_at->toIso8601String(),
            ])->reverse()->values();
        }

        return response()->json(['data' => $data], $status);
    }
}
