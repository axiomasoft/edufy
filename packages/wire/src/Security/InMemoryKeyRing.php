<?php

declare(strict_types=1);

namespace Edufy\Wire\Security;

use InvalidArgumentException;

final readonly class InMemoryKeyRing implements KeyRingInterface
{
    /** @param array<string, string> $keys */
    public function __construct(
        private string $activeKeyId,
        private array $keys,
    ) {
        if (! isset($keys[$activeKeyId]) || strlen($keys[$activeKeyId]) < 32) {
            throw new InvalidArgumentException('Active HMAC key must exist and be at least 32 bytes.');
        }
    }

    public function activeKeyId(): string
    {
        return $this->activeKeyId;
    }

    public function secretFor(string $keyId): ?string
    {
        return $this->keys[$keyId] ?? null;
    }
}
