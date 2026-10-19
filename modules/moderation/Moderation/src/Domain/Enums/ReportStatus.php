<?php

declare(strict_types=1);

namespace Moderation\Domain\Enums;

enum ReportStatus: string
{
    case Open = 'open';
    case InReview = 'in_review';
    case Resolved = 'resolved';
    case Dismissed = 'dismissed';
}
