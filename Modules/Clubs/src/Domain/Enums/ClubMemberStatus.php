<?php

declare(strict_types=1);

namespace Clubs\Domain\Enums;

enum ClubMemberStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Left = 'left';
    case Rejected = 'rejected';
    case Removed = 'removed';
}
