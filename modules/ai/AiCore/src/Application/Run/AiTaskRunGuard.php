<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Application\Dictation\ConfirmDictation;
use AiCore\Domain\Enums\AgentCode;
use LogicException;

final class AiTaskRunGuard
{
    /** @var list<class-string> */
    private const ALLOWED = [
        StartAgentRun::class,
        ExecuteRunExecution::class,
        SettleRunExecution::class,
        ConfirmAgentRun::class,
        ConfirmDictation::class,
        RejectAgentRun::class,
        CancelAgentRun::class,
        CompleteAgentRun::class,
        'AiCore\\Application\\Jobs\\SweepStaleRunsJob',
    ];

    public function invokedByRunner(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (in_array($frame['class'] ?? '', self::ALLOWED, true)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $snapshot */
    public function canAutoComplete(array $snapshot): bool
    {
        return ($snapshot['confirm_required'] ?? false) === false;
    }

    /** @param array<string, mixed> $snapshot */
    public function requiresConfirmation(array $snapshot): bool
    {
        return ($snapshot['confirm_required'] ?? false) === true
            && ($snapshot['agent_code'] ?? '') !== AgentCode::Crisis->value;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    public function isTimeoutFailure(array $snapshot, array $payload): bool
    {
        return ($payload['error'] ?? null) === 'timeout';
    }

    public function assertRunner(): void
    {
        if (! $this->invokedByRunner()) {
            throw new LogicException('Ai task lifecycle is only reachable through AgentRunner actions.');
        }
    }
}
