<?php

declare(strict_types=1);

namespace Edufy\Wire;

final readonly class Deadline
{
    public const string HEADER = 'Edufy-Deadline-Remaining-Ms';

    public const int SAFETY_MARGIN_MS = 50;

    public const int MIN_CALL_BUDGET_MS = 100;

    public function __construct(private int|float $expiresAtMonotonicNs) {}

    public static function fromRemainingMs(int $remainingMs): self
    {
        return new self(hrtime(true) + max(0, $remainingMs) * 1_000_000);
    }

    public static function fromIncomingHeader(?string $headerValue, int $localMaxMs): self
    {
        $valid = $headerValue !== null && preg_match('/^[0-9]{1,9}$/D', $headerValue) === 1;

        return self::fromRemainingMs($valid ? min($localMaxMs, (int) $headerValue) : $localMaxMs);
    }

    public function remainingMs(): int
    {
        $diffNs = $this->expiresAtMonotonicNs - hrtime(true);

        return $diffNs <= 0 ? 0 : intdiv((int) $diffNs, 1_000_000);
    }

    public function isExhausted(): bool
    {
        return $this->remainingMs() <= 0;
    }

    public function outboundBudgetMs(int $localClassBudgetMs): ?int
    {
        $available = $this->remainingMs() - self::SAFETY_MARGIN_MS;

        return $available < self::MIN_CALL_BUDGET_MS ? null : min($localClassBudgetMs, $available);
    }

    public function sqlStatementTimeoutMs(string $timeoutClass = 'default'): int
    {
        return max(100, min($this->remainingMs() - 100, $timeoutClass === 'sensitive' ? 5000 : 1500));
    }
}
