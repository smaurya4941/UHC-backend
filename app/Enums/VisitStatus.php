<?php

namespace App\Enums;

enum VisitStatus: string
{
    case Requested = 'requested';
    case Scheduled = 'scheduled';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';

    public function isOpen(): bool
    {
        return $this === self::Requested || $this === self::Scheduled;
    }
}
