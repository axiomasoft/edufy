<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Run;

use AiCore\Application\Run\CancelAgentRun;
use AiCore\Contracts\AgentRunCancellation;
use AiCore\Infrastructure\Composition\OwnerAdmission;

final readonly class AgentRunCancellationImpl implements AgentRunCancellation
{
    public function __construct(private CancelAgentRun|false|null $cancel = null) {}

    public function cancel(string $taskId, ?string $actorId = null): void
    {
        OwnerAdmission::resolve($this->cancel, CancelAgentRun::class)->execute(taskId: $taskId, actorId: $actorId);
    }
}
