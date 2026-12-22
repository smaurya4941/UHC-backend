<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Payments\VerifyOnlinePaymentRequest;
use App\Services\Payments\OnlinePayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Prepaid booking with Razorpay (22 Dec 2026).
 *
 *  POST /appointments/{reference}/payment/order   patient: open (or reuse) the order, get Checkout options
 *  POST /appointments/{reference}/payment/verify  patient: hand over what Checkout returned
 *  POST /webhooks/razorpay                        Razorpay → us, signed with the webhook secret (no session)
 *
 * The order and verify calls are naturally idempotent (one open order per appointment, one receipt per payment id),
 * so they do not need an Idempotency-Key.
 */
class OnlinePaymentController
{
    public function __construct(private OnlinePayments $payments, private AppointmentController $appointments) {}

    public function order(Request $r, string $reference): JsonResponse
    {
        $a = $this->appointments->findFor($r->user(), $reference);

        return response()->json(['data' => $this->payments->checkout($r->user(), $a)]);
    }

    public function verify(VerifyOnlinePaymentRequest $r, string $reference): JsonResponse
    {
        $a = $this->appointments->findFor($r->user(), $reference);
        $this->payments->verifyCheckout($r->user(), $a, $r->validated());

        return $this->appointments->show($r, $a->reference);
    }

    /** Always 200 once the signature is valid, unless a retry could help (then 5xx and Razorpay delivers again). */
    public function webhook(Request $r): JsonResponse
    {
        $result = $this->payments->handleWebhook($r->getContent(), $r->header('X-Razorpay-Signature'), $r->header('X-Razorpay-Event-Id'));

        return response()->json(['data' => ['result' => $result]]);
    }
}
