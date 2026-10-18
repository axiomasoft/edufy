<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Ai\AgentTaskReader;

/** A2.5: ai capability is not available in the school service until pending:C4.2; every call throws before any SQL/IO. */
final class AiAgentTaskReader implements AgentTaskReader
{
    public function status(string $taskId): string
    {
        throw new CapabilityUnavailable('school.ai.agent_task_reader.status', 'ai', 'pending:school.ai.agent_task_reader.status');
    }

    public function output(string $taskId): ?array
    {
        throw new CapabilityUnavailable('school.ai.agent_task_reader.output', 'ai', 'pending:school.ai.agent_task_reader.output');
    }

    public function isAwaitingConfirmation(string $taskId): bool
    {
        throw new CapabilityUnavailable('school.ai.agent_task_reader.isAwaitingConfirmation', 'ai', 'pending:school.ai.agent_task_reader.isAwaitingConfirmation');
    }

    public function isAttested(string $taskId): bool
    {
        throw new CapabilityUnavailable('school.ai.agent_task_reader.isAttested', 'ai', 'pending:school.ai.agent_task_reader.isAttested');
    }

    public function isCancellable(string $taskId): bool
    {
        throw new CapabilityUnavailable('school.ai.agent_task_reader.isCancellable', 'ai', 'pending:school.ai.agent_task_reader.isCancellable');
    }
}
