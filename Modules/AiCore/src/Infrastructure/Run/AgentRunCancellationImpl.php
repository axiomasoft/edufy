<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Run;

use AiCore\Application\Run\CancelAgentRun;
use AiCore\Contracts\AgentRunCancellation;

final readonly class AgentRunCancellationImpl implements AgentRunCancellation
{
    public function __construct(private CancelAgentRun|false|null $cancel = null) {}

    public function cancel(string $taskId, ?string $actorId = null): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->cancel, \AiCore\Application\Run\CancelAgentRun::class)->execute(taskId: $taskId, actorId: $actorId);
    }
}
