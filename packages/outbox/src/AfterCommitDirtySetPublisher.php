<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Outbox\Coordinator\DirtySetCoordinatorInterface;
use Illuminate\Database\Connection;

/**
 * Signals the dirty-set coordinator strictly after SQL commit (zero I/O inside DB TX, S04/S06).
 */
final readonly class AfterCommitDirtySetPublisher
{
    public function __construct(private DirtySetCoordinatorInterface $coordinator) {}

    public function publishAfterCommit(Connection $connection, string $scopeKey): void
    {
        $connection->afterCommit(function () use ($scopeKey): void {
            $this->coordinator->markDirty($scopeKey);
        });
    }
}
