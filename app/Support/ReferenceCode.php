<?php

namespace App\Support;

use App\Models\Appointment;

/**
 * Readable, non-sequential appointment codes such as UHC-7K3Q9M (P4-27).
 * The alphabet skips 0/O and 1/I so codes can be read out over the phone.
 * 32^6 ≈ 1.07 billion codes; the unique index is the final guarantee.
 */
class ReferenceCode
{
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public const PATTERN = '/^UHC-[2-9A-HJ-NP-Z]{6}$/';

    public static function appointment(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $code = 'UHC-';
            for ($c = 0; $c < 6; $c++) {
                $code .= self::ALPHABET[random_int(0, 31)];
            }
            if (! Appointment::where('reference', $code)->exists()) {
                return $code;
            }
        }

        throw new \RuntimeException('Could not allocate an appointment reference.');
    }

    public static function normalize(string $value): string
    {
        return strtoupper(trim($value));
    }
}
