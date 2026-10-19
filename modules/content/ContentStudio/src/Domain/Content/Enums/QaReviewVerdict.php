<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Enums;

enum QaReviewVerdict: string
{
    case Approved = 'approved';
    case Rejected = 'rejected';
    case NeedsRework = 'needs_rework';
}
