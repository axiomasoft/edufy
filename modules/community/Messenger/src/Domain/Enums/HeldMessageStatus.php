<?php

declare(strict_types=1);

namespace Messenger\Domain\Enums;

enum HeldMessageStatus: string
{
    case Held = 'held';
    case Blocked = 'blocked';
    case Released = 'released';
    case Discarded = 'discarded';
}
