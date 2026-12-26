<?php

declare(strict_types=1);

namespace Edufy\Wire\Replay;

interface NonceReplayStoreInterface
{
    /**
     * Atomically records a nonce with TTL; returns false if the nonce was already seen.
     */
    #[\NoDiscard]
    public function remember(string $issuerService, string $nonce, int $ttlSeconds): bool;
}
