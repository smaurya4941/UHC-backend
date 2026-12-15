<?php

namespace App\Enums;

/** Who a testimonial is from. Shown as a badge on the public site. */
enum TestimonialRole: string
{
    case Patient = 'patient';
    case Doctor = 'doctor';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
