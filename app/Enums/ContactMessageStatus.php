<?php

namespace App\Enums;

/** Contact-us message handling by the admin (21 Dec 2026). */
enum ContactMessageStatus: string
{
    case New = 'new';
    case InProgress = 'in_progress';
    case Resolved = 'resolved';
}
