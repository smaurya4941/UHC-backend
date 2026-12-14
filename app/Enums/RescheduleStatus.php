<?php

namespace App\Enums;

/** Reschedule request lifecycle (FRD §6.5). Only one Pending request per appointment. */
enum RescheduleStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
    case Expired = 'expired';
}
