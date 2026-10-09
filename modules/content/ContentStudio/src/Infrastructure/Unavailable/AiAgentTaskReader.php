<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: ai capability is not available in the content service until pending:C4.2; every call throws before any SQL/IO. */
final class AiAgentTaskReader implements AgentTaskReader
{
    public function status(string $taskId): string
    {
        throw new CapabilityUnavailable('content.ai.agent_task_reader.status', 'ai', 'pending:C4.2');
    }

    public function output(string $taskId): ?array
    {
        throw new CapabilityUnavailable('content.ai.agent_task_reader.output', 'ai', 'pending:C4.2');
    }

    public function isAwaitingConfirmation(string $taskId): bool
    {
        throw new CapabilityUnavailable('content.ai.agent_task_reader.isAwaitingConfirmation', 'ai', 'pending:C4.2');
    }

    public function isAttested(string $taskId): bool
    {
        throw new CapabilityUnavailable('content.ai.agent_task_reader.isAttested', 'ai', 'pending:C4.2');
    }

    public function isCancellable(string $taskId): bool
    {
        throw new CapabilityUnavailable('content.ai.agent_task_reader.isCancellable', 'ai', 'pending:C4.2');
    }
}
