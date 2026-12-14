<?php

namespace App\Enums;

/** Rental enquiry lifecycle (Phase 2 §6.9). "Allocated" is a derived badge, not a status. */
enum EnquiryStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case VisitScheduled = 'visit_scheduled';
    case UnderDiscussion = 'under_discussion';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';

    /** @return list<self> */
    public function next(): array
    {
        return match ($this) {
            self::New => [self::Contacted, self::Rejected, self::Withdrawn],
            self::Contacted => [self::VisitScheduled, self::UnderDiscussion, self::Rejected, self::Withdrawn],
            self::VisitScheduled => [self::VisitScheduled, self::UnderDiscussion, self::Rejected, self::Withdrawn],
            self::UnderDiscussion => [self::VisitScheduled, self::Accepted, self::Rejected, self::Withdrawn],
            self::Accepted => [self::Rejected, self::Withdrawn],
            self::Rejected, self::Withdrawn => [],
        };
    }

    public function isOpen(): bool
    {
        return in_array($this, [self::New, self::Contacted, self::VisitScheduled, self::UnderDiscussion], true);
    }

    public function isClosed(): bool
    {
        return in_array($this, [self::Rejected, self::Withdrawn], true);
    }
}
