<?php

namespace App\Enums;

enum VerificationStatus: string
{
    case Draft = 'draft';
    case PendingReview = 'pending_review';
    case Verified = 'verified';
    case Rejected = 'rejected';
    case Revoked = 'revoked';
}
