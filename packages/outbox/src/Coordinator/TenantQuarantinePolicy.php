<?php

declare(strict_types=1);

namespace Edufy\Outbox\Coordinator;

final readonly class TenantQuarantinePolicy
{
    public function __construct(
        public int $baseSeconds = 5,
        public int $maxSeconds = 300,
    ) {}

    /**
     * Equal Jitter exponential backoff in [B/2, B].
     */
    #[\NoDiscard]
    public function backoffSeconds(int $consecutiveFailures, ?float $jitterSample = null): int
    {
        $failures = max(1, $consecutiveFailures);
        $cap = min($this->maxSeconds, $this->baseSeconds * (2 ** min($failures - 1, 10)));
        $half = intdiv($cap, 2);
        $sample = $jitterSample ?? (random_int(0, 1000) / 1000.0);
        $clamped = max(0.0, min(1.0, $sample));

        return max(1, $half + (int) round($clamped * ($cap - $half)));
    }
}
