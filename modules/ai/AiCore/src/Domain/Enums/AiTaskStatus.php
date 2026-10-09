<?php

declare(strict_types=1);

namespace AiCore\Domain\Enums;

enum AiTaskStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case AwaitingConfirmation = 'awaiting_confirmation';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
