<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Ai\TaskConfirmation;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class AiTaskConfirmation implements TaskConfirmation
{
    public function confirm(string $taskId, string $actorId, ?string $operationId = null): void
    {
        throw new CapabilityUnavailable('school.ai.task_confirmation.confirm', 'ai', 'pending:school.ai.task_confirmation.confirm');
    }

    public function reject(string $taskId, string $actorId, string $reason): void
    {
        throw new CapabilityUnavailable('school.ai.task_confirmation.reject', 'ai', 'pending:school.ai.task_confirmation.reject');
    }
}
