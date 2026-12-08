<?php

namespace App\Support;

/**
 * Correlation id for the current HTTP request (Phase 4 §12). Set by the AssignRequestId
 * middleware, returned in the X-Request-Id header and in every error body, attached to
 * log lines and audit rows, so one id links a user's error report to the server logs.
 */
class RequestId
{
    private static ?string $current = null;

    public static function set(?string $id): void
    {
        self::$current = $id;
    }

    public static function current(): ?string
    {
        return self::$current;
    }
}
