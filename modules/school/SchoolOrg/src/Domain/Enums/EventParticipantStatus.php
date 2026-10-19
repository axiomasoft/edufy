<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Enums;

enum EventParticipantStatus: string
{
    case Invited = 'invited';
    case Confirmed = 'confirmed';
    case Declined = 'declined';
    case Present = 'present';
    case Absent = 'absent';
}
