<?php

namespace App\Support;

/**
 * Indian mobile numbers, stored as +91XXXXXXXXXX.
 */
class Phone
{
    public const PATTERN = '/^\+91[6-9]\d{9}$/';

    /** Accepts "98765 43210", "09876543210", "+91-98765-43210" → "+919876543210". Leaves junk as-is for validation to reject. */
    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value) || trim($value) === '') {
            return $value === '' ? null : $value;
        }

        $digits = preg_replace('/\D+/', '', $value);

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return strlen($digits) === 10 ? '+91'.$digits : $value;
    }
}
