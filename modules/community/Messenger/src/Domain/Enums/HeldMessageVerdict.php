<?php

declare(strict_types=1);

namespace Messenger\Domain\Enums;

enum HeldMessageVerdict: string
{
    case QueueToHuman = 'queue_to_human';
    case HardBlock = 'hard_block';
}
