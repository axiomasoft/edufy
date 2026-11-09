<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Enums;

enum SchoolEventKind: string
{
    case ParentMeeting = 'parent_meeting';
    case Assembly = 'assembly';
    case Excursion = 'excursion';
    case Olympiad = 'olympiad';
    case OpenDay = 'open_day';
    case Other = 'other';
}
