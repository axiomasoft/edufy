<?php

declare(strict_types=1);

namespace Edufy\Testing\Tests;

use Edufy\Outbox\Coordinator\DirtySetCoordinatorInterface;
use Edufy\Outbox\Coordinator\TenantQuarantinePolicy;
use Edufy\Outbox\Worker\FaultIsolatedWorkerLoop;
use Edufy\Outbox\Worker\RuntimePoisonedException;
use PHPUnit\Framework\TestCase;

final class OutboxFlexCrmPrimitivesTest extends TestCase
{
    public function test_fault_isolated_worker_loop_quarantines_and_detects_tx_leak(): void
    {
        $quarantined = [];
        $coord = new class($quarantined) implements DirtySetCoordinatorInterface
        {
            /** @param list<string> $q */
            public function __construct(public array &$q) {}

            public function markDirty(string $scopeKey): void {}

            public function claimBatch(int $limit): array
            {
                return ['ok', 'bad'];
            }

            public function acknowledge(string $scopeKey): void {}

            public function quarantine(string $scopeKey, int $seconds): void
            {
                $this->q[] = $scopeKey;
            }
        };
        $txDepth = 0;
        $loop = new FaultIsolatedWorkerLoop(
            $coord,
            new TenantQuarantinePolicy,
            static function (string $scope): void {
                if ($scope === 'bad') {
                    throw new \RuntimeException('boom');
                }
            },
            static function () use (&$txDepth): int {
                return $txDepth;
            },
            static fn (): int => 100,
        );
        $res = $loop->runSlice();
        self::assertSame(['processed' => 1, 'quarantined' => 1], $res);
        self::assertSame(['bad'], $quarantined);

        $txDepth = 1;
        $this->expectException(RuntimePoisonedException::class);
        (void) $loop->runSlice();
    }
}
