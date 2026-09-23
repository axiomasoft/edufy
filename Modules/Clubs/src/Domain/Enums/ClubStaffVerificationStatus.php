<?php

declare(strict_types=1);

namespace Clubs\Domain\Enums;

enum ClubStaffVerificationStatus: string
{
    case Submitted = 'submitted';
    case Prescreen = 'prescreen';
    case PrescreenHold = 'prescreen_hold';
    case InReview = 'in_review';
    case ChangesRequested = 'changes_requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
}
