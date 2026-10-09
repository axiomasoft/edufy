<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Ai\AgentTaskReader;

/** A2.4: ai capability is not available in the moderation service until pending:C4.2; every call throws before any SQL/IO. */
final class AiAgentTaskReader implements AgentTaskReader
{
    public function status(string $taskId): string
    {
        throw new CapabilityUnavailable('moderation.ai.agent_task_reader.status', 'ai', 'pending:C4.2');
    }

    public function output(string $taskId): ?array
    {
        throw new CapabilityUnavailable('moderation.ai.agent_task_reader.output', 'ai', 'pending:C4.2');
    }

    public function isAwaitingConfirmation(string $taskId): bool
    {
        throw new CapabilityUnavailable('moderation.ai.agent_task_reader.isAwaitingConfirmation', 'ai', 'pending:C4.2');
    }

    public function isAttested(string $taskId): bool
    {
        throw new CapabilityUnavailable('moderation.ai.agent_task_reader.isAttested', 'ai', 'pending:C4.2');
    }

    public function isCancellable(string $taskId): bool
    {
        throw new CapabilityUnavailable('moderation.ai.agent_task_reader.isCancellable', 'ai', 'pending:C4.2');
    }
}
