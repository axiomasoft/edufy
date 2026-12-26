<?php

declare(strict_types=1);

namespace Edufy\Wire;

use InvalidArgumentException;

/**
 * Monotonic deadline budget helper (S03): reserves 150ms, enforces caller >= 201ms and receiver >= 151ms.
 */
final readonly class WireDeadlineBudget
{
    public const int RESERVE_MS = 150;

    public const int MIN_RECEIVER_MS = 151;

    public const int MIN_CALLER_MS = 201;

    public function __construct(public int $remainingMs)
    {
        if ($remainingMs < 0) {
            throw new InvalidArgumentException('Remaining budget cannot be negative.');
        }
    }

    #[\NoDiscard]
    public function canDispatchDownstream(): bool
    {
        return $this->remainingMs >= self::MIN_CALLER_MS;
    }

    #[\NoDiscard]
    public function downstreamBudgetMs(): int
    {
        return max(0, $this->remainingMs - self::RESERVE_MS);
    }

    #[\NoDiscard]
    public function statementTimeoutSql(): string
    {
        $ms = max(1, $this->downstreamBudgetMs());

        return "SET LOCAL statement_timeout = '{$ms}ms'";
    }
}
