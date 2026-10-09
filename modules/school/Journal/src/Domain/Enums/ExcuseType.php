<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum ExcuseType: string
{
    case Sick = 'sick';
    case Family = 'family';
    case SchoolEvent = 'school_event';
    case Other = 'other';
}
