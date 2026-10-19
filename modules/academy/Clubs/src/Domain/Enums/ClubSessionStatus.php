<?php

declare(strict_types=1);

namespace Clubs\Domain\Enums;

enum ClubSessionStatus: string
{
    case Planned = 'planned';
    case Held = 'held';
    case Cancelled = 'cancelled';
}
