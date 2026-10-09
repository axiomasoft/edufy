<?php

declare(strict_types=1);

namespace Journal\Domain\Enums;

enum AbsenceReason: string
{
    case Sick = 'sick';
    case Family = 'family';
    case SchoolEvent = 'school_event';
    case Competition = 'competition';
    case Quarantine = 'quarantine';
    case Other = 'other';
}
