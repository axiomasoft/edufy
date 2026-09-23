<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Enums;

enum SchoolEventStatus: string
{
    case Planned = 'planned';
    case Held = 'held';
    case Cancelled = 'cancelled';
}
