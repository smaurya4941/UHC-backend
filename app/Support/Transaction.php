<?php

namespace App\Support;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs a write transaction and retries it on deadlock or lock-wait timeout
 * (Phase 4 §7: bounded, 3 attempts with jitter). After the last attempt the
 * caller gets 503 TRY_AGAIN instead of a raw database error.
 *
 * Inside an outer transaction (or a test's RefreshDatabase transaction) the
 * error is re-thrown: only the outermost level can safely retry.
 */
class Transaction
{
    use DetectsConcurrencyErrors;

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function run(Closure $callback, int $attempts = 3): mixed
    {
        return (new self)->attempt($callback, $attempts);
    }

    private function attempt(Closure $callback, int $attempts): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return DB::transaction($callback);
            } catch (Throwable $e) {
                if (DB::transactionLevel() > 0 || ! $this->causedByConcurrencyError($e)) {
                    throw $e;
                }
                if ($try >= $attempts) {
                    report($e);

                    throw new ApiException(503, 'TRY_AGAIN', 'The system is busy. Please try again.');
                }
                usleep(random_int(20_000, 120_000) * $try);
            }
        }
    }
}
