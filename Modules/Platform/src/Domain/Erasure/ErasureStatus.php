<?php

declare(strict_types=1);

namespace Platform\Domain\Erasure;

enum ErasureStatus: string
{
    case Received = 'received';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Rejected = 'rejected';
}
