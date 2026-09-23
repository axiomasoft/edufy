<?php

declare(strict_types=1);

namespace Showcase\Domain\Enums;

enum EnrollmentRequestStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case Approved = 'approved';
    case Enrolled = 'enrolled';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
}
