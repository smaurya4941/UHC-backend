<?php

namespace App\Enums;

/** Who created the appointment (FR-APT-013). */
enum AppointmentSource: string
{
    case Patient = 'patient';
    case Reception = 'reception';
    case Admin = 'admin';
}
