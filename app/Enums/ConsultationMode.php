<?php

namespace App\Enums;

/** Matches doctor_services.mode. Both modes share the doctor's time (G-06). */
enum ConsultationMode: string
{
    case Online = 'online';
    case InClinic = 'in_clinic';
}
