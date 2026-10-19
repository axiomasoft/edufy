<?php

declare(strict_types=1);

namespace Clubs\Domain\Enums;

enum ClubStaffRole: string
{
    case Leader = 'leader';
    case Assistant = 'assistant';
}
