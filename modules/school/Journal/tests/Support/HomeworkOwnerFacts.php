<?php

declare(strict_types=1);

namespace Journal\Tests\Support;

use Closure;
use Journal\Application\Ports\Ai\AgentRunCancellation;
use Journal\Application\Ports\Ai\AgentTaskReader;
use Journal\Application\Ports\Ai\TaskConfirmation;
use Journal\Contracts\JournalException;

/** Named component answers, never an AI implementation or proof of remote delivery/authority. */
final class HomeworkOwnerFacts implements AgentRunCancellation, AgentTaskReader, TaskConfirmation
{
    public string $state = 'awaiting_confirmation';

    public array $calls = [];

    private ?string $confirmedOperationId = null;

    public ?Closure $afterCommand = null;

    public function __construct(
        private readonly string $taskId,
        private readonly array $taskOutput = ['feedback' => 'Original proposal'],
    ) {}

    public function bind(): void
    {
        foreach ([AgentTaskReader::class, TaskConfirmation::class, AgentRunCancellation::class] as $port) {
            app()->instance($port, $this);
        }
    }

    public function status(string $taskId): string
    {
        return $taskId === $this->taskId ? $this->state : 'missing';
    }

    public function output(string $taskId): ?array
    {
        return $taskId === $this->taskId ? $this->taskOutput : null;
    }

    public function isAwaitingConfirmation(string $taskId): bool
    {
        return $this->status($taskId) === 'awaiting_confirmation';
    }

    public function isAttested(string $taskId): bool
    {
        return $this->status($taskId) === 'completed';
    }

    public function isCancellable(string $taskId): bool
    {
        return in_array($this->status($taskId), ['queued', 'running', 'awaiting_confirmation'], true);
    }

    public function confirm(string $taskId, string $actorId, ?string $operationId = null): void
    {
        if ($operationId !== null && $operationId === $this->confirmedOperationId) {
            return;
        }
        if ($this->state !== 'awaiting_confirmation') {
            throw new JournalException('AI has no confirmation receipt for this operation.');
        }
        $this->confirmedOperationId = $operationId;
        $this->answer('confirm', $taskId, $actorId, 'completed');
    }

    public function reject(string $taskId, string $actorId, string $reason): void
    {
        $this->answer('reject', $taskId, $actorId, 'rejected', $reason);
    }

    public function cancel(string $taskId, ?string $actorId = null): void
    {
        $this->answer('cancel', $taskId, $actorId, 'cancelled');
    }

    private function answer(string $command, string $taskId, ?string $actorId, string $state, ?string $reason = null): void
    {
        if ($taskId !== $this->taskId) {
            throw new \LogicException('No component answer for this task.');
        }
        $this->calls[] = compact('command', 'taskId', 'actorId', 'reason');
        $this->state = $state;
        ($this->afterCommand ?? static function (): void {})();
    }
}
