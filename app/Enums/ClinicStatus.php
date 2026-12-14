<?php

namespace App\Enums;

/** Stored operational state of a clinic. Occupancy is derived, never stored (RULE-RENT-13). */
enum ClinicStatus: string
{
    case Active = 'active';
    case Maintenance = 'maintenance';
    case Inactive = 'inactive';
}
