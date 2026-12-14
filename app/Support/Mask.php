<?php

namespace App\Support;

/** Partial contact details for staff lists (Phase 4 r1.1 item 12). */
class Mask
{
    /** +919876543210 → +91 ••••• •3210 */
    public static function phone(?string $phone): ?string
    {
        if ($phone === null || strlen($phone) < 4) {
            return $phone === null ? null : '••••';
        }

        return (str_starts_with($phone, '+91') ? '+91 ' : '').'••••• •'.substr($phone, -4);
    }

    /** asha.vale@example.com → a•••••••@example.com */
    public static function email(?string $email): ?string
    {
        if ($email === null || ! str_contains($email, '@')) {
            return $email === null ? null : '•••';
        }
        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 1).str_repeat('•', max(2, mb_strlen($local) - 1)).'@'.$domain;
    }
}
