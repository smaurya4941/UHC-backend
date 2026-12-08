<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A business/HTTP error with a machine-readable code (Phase 4 §11, Phase 3 handoff §8.2).
 * Rendered by bootstrap/app.php as:
 *
 *   {"error": {"code": "MFA_SETUP_REQUIRED", "message": "...", "fields": {}, "request_id": "..."}}
 *
 *   throw new ApiException(409, 'SLOT_UNAVAILABLE', 'Select another slot.');
 *
 * `$details` carries extra safe data the UI needs (e.g. the conflict list), never secrets.
 */
class ApiException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $fields
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
