<?php

declare(strict_types=1);

namespace Contingent\Domain\Enums;

enum ExpulsionStatus: string
{
    case Requested = 'requested';
    case InReview = 'in_review';
    case Approved = 'approved';
    case Expelled = 'expelled';
    case Cancelled = 'cancelled';
}
