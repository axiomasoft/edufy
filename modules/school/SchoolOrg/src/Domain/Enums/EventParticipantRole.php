<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Enums;

enum EventParticipantRole: string
{
    case Student = 'student';
    case Parent = 'parent';
    case Staff = 'staff';
    case Guest = 'guest';
}
