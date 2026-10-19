<?php

declare(strict_types=1);

namespace Platform\Domain\Erasure;

enum ErasureStatus: string
{
    case Received = 'received';
    case InProgress = 'in_progress';
    case Pending = 'pending';
    case Blocked = 'blocked';
    case Completed = 'completed';
    case Rejected = 'rejected';
}
