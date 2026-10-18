<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Ai\AgentTaskReader;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class AiAgentTaskReader implements AgentTaskReader
{
    public function status(string $taskId): string
    {
        throw new CapabilityUnavailable('content.ai.agent_task_reader.status', 'ai', 'pending:content.ai.agent_task_reader.status');
    }

    public function output(string $taskId): ?array
    {
        throw new CapabilityUnavailable('content.ai.agent_task_reader.output', 'ai', 'pending:content.ai.agent_task_reader.output');
    }

    public function isAwaitingConfirmation(string $taskId): bool
    {
        throw new CapabilityUnavailable('content.ai.agent_task_reader.isAwaitingConfirmation', 'ai', 'pending:content.ai.agent_task_reader.isAwaitingConfirmation');
    }

    public function isAttested(string $taskId): bool
    {
        throw new CapabilityUnavailable('content.ai.agent_task_reader.isAttested', 'ai', 'pending:content.ai.agent_task_reader.isAttested');
    }

    public function isCancellable(string $taskId): bool
    {
        throw new CapabilityUnavailable('content.ai.agent_task_reader.isCancellable', 'ai', 'pending:content.ai.agent_task_reader.isCancellable');
    }
}
