<?php

declare(strict_types=1);

namespace Edufy\Wire\Replay;

final class InMemoryRingNonceStore implements NonceReplayStoreInterface
{
    /** @var array<string, int> */
    private array $seen = [];

    public function __construct(private readonly int $maxEntries = 10_000) {}

    public function remember(string $issuerService, string $nonce, int $ttlSeconds): bool
    {
        $now = time();
        $key = $issuerService."\0".$nonce;
        if (isset($this->seen[$key]) && $this->seen[$key] > $now) {
            return false;
        }
        if (count($this->seen) >= $this->maxEntries) {
            $this->seen = array_filter($this->seen, static fn (int $exp): bool => $exp > $now);
            if (count($this->seen) >= $this->maxEntries) {
                array_shift($this->seen);
            }
        }
        $this->seen[$key] = $now + max(1, $ttlSeconds);

        return true;
    }
}
