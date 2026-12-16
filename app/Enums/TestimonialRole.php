<?php

namespace App\Enums;

/** The audience group a published testimonial belongs to. */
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
