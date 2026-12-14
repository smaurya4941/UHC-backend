<?php

namespace App\Support;

use App\Exceptions\ApiException;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Idempotency-Key handling for booking mutations (r1.0 §11, P4-18, D02-21).
 *
 *   [$model, $replayed] = $idempotency->run($user, $request->header('Idempotency-Key'),
 *       'appointments.create', $validated, fn () => $service->book(...), fn ($ref) => $loader($ref));
 *
 * - The key is scoped to the actor (or, for guests with no account, a fixed anonymous scope such as 'guest') and operation. Only a hash of it is stored.
 * - The first successful result is recorded in the SAME transaction as the business write.
 * - A retry with the same key and payload replays the stored result reference; the caller
 *   loads it again through its normal authorization. A different payload gets 409.
 * - Two concurrent requests with one key: the loser rolls back (slot taken or unique key)
 *   and then finds the winner's row, so it also replays instead of failing.
 * - Failures are not stored, so a failed request can be retried with the same key.
 */
class Idempotency
{
    public const HEADER = 'Idempotency-Key';

    private const KEY_PATTERN = '/^[A-Za-z0-9_\-:.]{8,100}$/';

    /**
     * @template T of Model
     *
     * @param  array<string, mixed>  $payload  validated input (what makes two requests "the same")
     * @param  Closure(): T  $work  performs the write; runs inside the transaction
     * @param  Closure(string): T  $replay  loads the stored result reference for this actor
     * @return array{0: T, 1: bool} the model and whether it was replayed
     */
    public function run(User|string $actor, ?string $key, string $operation, array $payload, Closure $work, Closure $replay): array
    {
        if ($key === null || ! preg_match(self::KEY_PATTERN, $key)) {
            throw new ApiException(428, 'IDEMPOTENCY_KEY_REQUIRED', 'Send an Idempotency-Key header (8–100 letters, digits, - _ : .).');
        }
        $ids = ['scope_hash' => hash('sha256', $actor instanceof User ? 'user:'.$actor->id : 'anon:'.$actor), 'operation' => $operation, 'key_hash' => hash('sha256', $key)];
        $requestHash = hash('sha256', json_encode(self::canonical($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if ($stored = $this->find($ids)) {
            return [$this->replay($stored, $requestHash, $replay), true];
        }
        DB::table('idempotency_keys')->where($ids)->where('expires_at', '<=', now())->delete();

        try {
            $model = Transaction::run(function () use ($work, $ids, $requestHash) {
                $model = $work();
                DB::table('idempotency_keys')->insert([...$ids,
                    'request_hash' => $requestHash,
                    'response_code' => $model->wasRecentlyCreated ? 201 : 200,
                    'resource_ref' => (string) $model->getRouteKey(),
                    'expires_at' => now()->addHours(config('uhc.idempotency_ttl_hours')),
                ]);

                return $model;
            });
        } catch (Throwable $e) {
            // Lost a race against a request with the same key? Then return what it produced.
            if ($stored = $this->find($ids)) {
                return [$this->replay($stored, $requestHash, $replay), true];
            }
            throw $e;
        }

        return [$model, false];
    }

    private function find(array $ids): ?object
    {
        return DB::table('idempotency_keys')->where($ids)->where('expires_at', '>', now())->first();
    }

    private function replay(object $stored, string $requestHash, Closure $replay): Model
    {
        if (! hash_equals($stored->request_hash, $requestHash)) {
            throw new ApiException(409, 'IDEMPOTENCY_KEY_REUSED', 'This request key was already used for a different request.');
        }

        return $replay($stored->resource_ref);
    }

    /** Key-sorted, so {"a":1,"b":2} and {"b":2,"a":1} hash the same. */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
