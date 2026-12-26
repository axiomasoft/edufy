<?php

declare(strict_types=1);

namespace Edufy\Outbox\Coordinator;

interface DirtySetCoordinatorInterface
{
    public function markDirty(string $scopeKey): void;

    /** @return list<string> */
    #[\NoDiscard]
    public function claimBatch(int $limit): array;

    public function acknowledge(string $scopeKey): void;

    public function quarantine(string $scopeKey, int $seconds): void;
}
