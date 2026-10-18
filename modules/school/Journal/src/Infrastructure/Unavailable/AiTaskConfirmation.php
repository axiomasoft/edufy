<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Ai\TaskConfirmation;

/** A2.5: ai capability is not available in the school service until pending:C4.2; every call throws before any SQL/IO. */
final class AiTaskConfirmation implements TaskConfirmation
{
    public function confirm(string $taskId, string $actorId): void
    {
        throw new CapabilityUnavailable('school.ai.task_confirmation.confirm', 'ai', 'pending:school.ai.task_confirmation.confirm');
    }

    public function reject(string $taskId, string $actorId, string $reason): void
    {
        throw new CapabilityUnavailable('school.ai.task_confirmation.reject', 'ai', 'pending:school.ai.task_confirmation.reject');
    }
}
