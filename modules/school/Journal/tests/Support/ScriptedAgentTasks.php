<?php

declare(strict_types=1);

namespace Journal\Tests\Support;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\Ports\Ai\AgentTaskReader;

/**
 * scripted answer of the ai owner (ai.agent_task_reader.*) for Journal tests; the production adapter stays
 * CapabilityUnavailable until its protocol exists. Only isAttested is scripted; every other read fails closed like the owner gap.
 */
final class ScriptedAgentTasks implements AgentTaskReader
{
    /** @param list<string> $attested */
    private function __construct(private array $attested) {}

    public static function bind(string ...$attested): self
    {
        $tasks = new self(array_values($attested));
        app()->instance(AgentTaskReader::class, $tasks);

        return $tasks;
    }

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
        return in_array($taskId, $this->attested, true);
    }

    public function isCancellable(string $taskId): bool
    {
        throw new CapabilityUnavailable('school.ai.agent_task_reader.isCancellable', 'ai', 'pending:school.ai.agent_task_reader.isCancellable');
    }
}
