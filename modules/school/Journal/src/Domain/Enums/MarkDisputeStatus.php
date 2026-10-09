<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum MarkDisputeStatus: string
{
    case Open = 'open';
    case UnderReview = 'under_review';
    case Upheld = 'upheld';
    case Dismissed = 'dismissed';
}
