<?php

namespace App\Services\Payments;

use App\Exceptions\ApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin client for the Razorpay REST API (https://razorpay.com/docs/api/) and its signatures.
 *
 * - Orders:   POST /orders                 an order fixes the amount before checkout opens
 * - Payments: GET  /payments/{id}          the server's own check of what the browser reported
 *             POST /payments/{id}/capture  for accounts that do not auto-capture
 * - Checkout signature:  HMAC-SHA256(order_id + "|" + payment_id, key_secret)
 * - Webhook signature:   HMAC-SHA256(raw request body, webhook_secret)
 *
 * Secrets never leave this class: they are not logged, not returned and not put in exceptions.
 * Network or gateway failures become 502 PAYMENT_GATEWAY_ERROR (the patient may retry).
 */
class RazorpayGateway
{
    public const NAME = 'razorpay';

    public function isConfigured(): bool
    {
        return filled(config('services.razorpay.key_id')) && filled(config('services.razorpay.key_secret'));
    }

    public function keyId(): string
    {
        return (string) config('services.razorpay.key_id');
    }

    /**
     * @param  array<string, string>  $notes  shown in the Razorpay dashboard (no personal or clinical data)
     * @return array<string, mixed> the order entity (id, amount, currency, status …)
     */
    public function createOrder(int $amountMinor, string $currency, string $receipt, array $notes): array
    {
        // Not retried: Razorpay orders have no idempotency key, so a retry after a lost response could open a second order.
        return $this->send('post', '/orders', [
            'amount' => $amountMinor,
            'currency' => $currency,
            'receipt' => mb_substr($receipt, 0, 40),
            'notes' => $notes,
        ]);
    }

    /** @return array<string, mixed> the payment entity (id, order_id, amount, currency, status, method …) */
    public function fetchPayment(string $paymentId): array
    {
        return $this->send('get', '/payments/'.rawurlencode($paymentId), retry: true);
    }

    /** @return array<string, mixed> the captured payment entity */
    public function capture(string $paymentId, int $amountMinor, string $currency): array
    {
        return $this->send('post', '/payments/'.rawurlencode($paymentId).'/capture', ['amount' => $amountMinor, 'currency' => $currency]);
    }

    /** The signature Checkout hands to the browser after a successful payment. */
    public function checkoutSignatureValid(string $orderId, string $paymentId, string $signature): bool
    {
        $secret = (string) config('services.razorpay.key_secret');

        return $secret !== '' && hash_equals(hash_hmac('sha256', $orderId.'|'.$paymentId, $secret), $signature);
    }

    /** X-Razorpay-Signature over the exact raw body (never a re-encoded JSON). */
    public function webhookSignatureValid(string $rawBody, ?string $signature): bool
    {
        $secret = (string) config('services.razorpay.webhook_secret');

        return $secret !== '' && is_string($signature) && $signature !== ''
            && hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
    }

    /** @return array<string, mixed> */
    private function send(string $method, string $path, array $body = [], bool $retry = false): array
    {
        if (! $this->isConfigured()) {
            throw new ApiException(503, 'PAYMENTS_UNAVAILABLE', 'Online payment is not available right now. Please try again later or contact the clinic.');
        }
        try {
            $response = $this->client($retry)->{$method}(config('services.razorpay.base_url').$path, $method === 'get' ? [] : $body);
        } catch (ConnectionException $e) {
            Log::warning('Razorpay unreachable', ['path' => $this->safePath($path), 'error' => $e->getMessage()]);
            throw $this->unavailable();
        }
        if ($response->successful()) {
            return (array) $response->json();
        }
        $this->logFailure($path, $response);
        if ($response->status() === 400) {
            // A request Razorpay refused (for example capturing an already captured payment). The caller decides.
            throw new ApiException(409, 'PAYMENT_GATEWAY_REJECTED', 'The payment provider could not complete this step.', details: [
                'gateway_code' => (string) $response->json('error.code', ''),
                'gateway_reason' => mb_substr((string) $response->json('error.description', ''), 0, 200),
            ]);
        }
        throw $this->unavailable();
    }

    private function client(bool $retry): PendingRequest
    {
        $request = Http::withBasicAuth($this->keyId(), (string) config('services.razorpay.key_secret'))
            ->acceptJson()->asJson()
            ->connectTimeout(5)
            ->timeout((int) config('services.razorpay.timeout', 15));

        // Only safe reads are retried, and only on connection errors or 5xx.
        return $retry ? $request->retry(2, 300, fn ($e) => $e instanceof ConnectionException || ($e->response?->serverError() ?? false), throw: false) : $request;
    }

    private function logFailure(string $path, Response $response): void
    {
        Log::warning('Razorpay request failed', [
            'path' => $this->safePath($path),
            'status' => $response->status(),
            'code' => $response->json('error.code'),
            'description' => mb_substr((string) $response->json('error.description', ''), 0, 200),
        ]);
    }

    /** Ids are not secret, but keep logs short and uniform. */
    private function safePath(string $path): string
    {
        return preg_replace('#/(pay|order)_[A-Za-z0-9]+#', '/$1_…', $path) ?? $path;
    }

    private function unavailable(): ApiException
    {
        return new ApiException(502, 'PAYMENT_GATEWAY_ERROR', 'We could not reach the payment provider. Please try again in a moment.');
    }
}
