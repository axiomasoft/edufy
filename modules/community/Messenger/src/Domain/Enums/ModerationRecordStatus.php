<?php

declare(strict_types=1);

namespace Messenger\Domain\Enums;

enum ModerationRecordStatus: string
{
    case Flagged = 'flagged';
    case Pending = 'pending';
    case Hidden = 'hidden';
}
