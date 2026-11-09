<?php

declare(strict_types=1);

namespace Tests\Support;

use LogicException;
use Platform\Contracts\SettingsPort;

/** Notification tests provide reads and reject unexpected settings administration. */
abstract class ReadOnlySettings implements SettingsPort
{
    public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        throw new LogicException('Unexpected settings mutation.');
    }

    public function forget(string $key, string $level, ?string $scopeId, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        throw new LogicException('Unexpected settings mutation.');
    }

    public function resolveMany(array $keys, array $scopeIds = []): array
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->resolve(key: $key, scopeIds: $scopeIds);
        }

        return $values;
    }

    public function explain(string $key, array $scopeIds = [], bool $authoritative = false): array
    {
        throw new LogicException('Unexpected settings administration.');
    }

    public function registerScope(string $level, callable $authorize): void
    {
        throw new LogicException('Unexpected settings registration.');
    }

    public function registerParents(string $level, callable $parents): void
    {
        throw new LogicException('Unexpected settings registration.');
    }
}
