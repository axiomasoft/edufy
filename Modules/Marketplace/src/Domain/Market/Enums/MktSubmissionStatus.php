<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Enums;

enum MktSubmissionStatus: string
{
    case Submitted = 'submitted';
    case Prescreen = 'prescreen';
    case InReview = 'in_review';
    case ChangesRequested = 'changes_requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
}
