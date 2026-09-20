<?php

declare(strict_types=1);

namespace Messenger\Domain\Enums;

enum ModerationVerdict: string
{
    case Warn = 'warn';
    case QueueToHuman = 'queue_to_human';
}
