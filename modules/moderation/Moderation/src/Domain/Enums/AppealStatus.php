<?php

declare(strict_types=1);

namespace Moderation\Domain\Enums;

enum AppealStatus: string
{
    case Submitted = 'submitted';
    case UnderReview = 'under_review';
    case Upheld = 'upheld';
    case Overturned = 'overturned';
}
