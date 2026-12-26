<?php

declare(strict_types=1);

namespace Edufy\Outbox\Worker;

use Edufy\Outbox\Coordinator\DirtySetCoordinatorInterface;
use Edufy\Outbox\Coordinator\TenantQuarantinePolicy;
use Throwable;

/**
 * Fault-isolated outbox worker loop (S06):
 * enforces batch cap (50), slice budget (1500ms), detects open-TX leaks -> RuntimePoisonedException (exit 75),
 * and quarantines failing tenants with Equal Jitter backoff.
 */
final readonly class FaultIsolatedWorkerLoop
{
    public const int MAX_BATCH = 50;

    public const int MAX_SLICE_MS = 1500;

    /**
     * @param  \Closure(string): void  $processScope
     * @param  \Closure(): int  $activeTransactionDepth
     * @param  \Closure(): int  $monotonicMs
     */
    public function __construct(
        private DirtySetCoordinatorInterface $coordinator,
        private TenantQuarantinePolicy $quarantinePolicy,
        private \Closure $processScope,
        private \Closure $activeTransactionDepth,
        private \Closure $monotonicMs,
        private int $maxBatch = self::MAX_BATCH,
        private int $maxSliceMs = self::MAX_SLICE_MS,
    ) {}

    /** @return array{processed: int, quarantined: int} */
    #[\NoDiscard]
    public function runSlice(): array
    {
        $started = ($this->monotonicMs)();
        $scopes = $this->coordinator->claimBatch($this->maxBatch);
        $processed = 0;
        $quarantined = 0;
        $failureCounts = [];

        foreach ($scopes as $scope) {
            if ((($this->monotonicMs)() - $started) >= $this->maxSliceMs) {
                break;
            }
            try {
                ($this->processScope)($scope);
                if (($this->activeTransactionDepth)() > 0) {
                    throw new RuntimePoisonedException(sprintf('Open transaction leaked after processing scope "%s" (S06).', $scope));
                }
                $this->coordinator->acknowledge($scope);
                $processed++;
            } catch (RuntimePoisonedException $e) {
                throw $e;
            } catch (Throwable) {
                if (($this->activeTransactionDepth)() > 0) {
                    throw new RuntimePoisonedException(sprintf('Transaction left open on failure for scope "%s" (S06).', $scope));
                }
                $failureCounts[$scope] = ($failureCounts[$scope] ?? 0) + 1;
                $backoff = $this->quarantinePolicy->backoffSeconds($failureCounts[$scope]);
                $this->coordinator->quarantine($scope, $backoff);
                $quarantined++;
            }
        }

        return ['processed' => $processed, 'quarantined' => $quarantined];
    }
}
