<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Knowledge\Enums;

enum KbLegalStatus: string
{
    case Unreviewed = 'unreviewed';
    case LegalReviewPending = 'legal_review_pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
