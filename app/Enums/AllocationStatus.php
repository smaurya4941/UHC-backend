<?php

namespace App\Enums;

/** Stored allocation status; read ClinicAllocation::effectiveStatus() for the date-aware value (Phase 2 §6.11). */
enum AllocationStatus: string
{
    case Scheduled = 'scheduled';
    case Active = 'active';
    case Ended = 'ended';
    case Terminated = 'terminated';
    case Cancelled = 'cancelled';
}
