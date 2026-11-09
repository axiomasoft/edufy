<?php

declare(strict_types=1);

namespace Moderation\Domain\Enums;

enum HeldContentStatus: string
{
    case Held = 'held';
    case Resolved = 'resolved';
}
