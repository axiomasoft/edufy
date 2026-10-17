<?php

declare(strict_types=1);

namespace Government\Tests\Fixtures;

use Government\Application\Ports\Platform\SettingsPort;

/** Explicit configuration fixture. It supplies no actor, grant, file, source facts or byte acceptance. */
final class ExportSettings implements SettingsPort
{
    public function resolve(string $key, array $scopeIds = []): mixed
    {
        return $key === 'gov.contingent_export_format' ? 'csv' : '2026-01-01';
    }

    public function resolveMany(array $keys, array $scopeIds = []): array
    {
        throw new \LogicException('Not an export fixture operation.');
    }

    public function explain(string $key, array $scopeIds = [], bool $authoritative = false): array
    {
        throw new \LogicException('Not an export fixture operation.');
    }

    public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        throw new \LogicException('Not an export fixture operation.');
    }

    public function forget(string $key, string $level, ?string $scopeId, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        throw new \LogicException('Not an export fixture operation.');
    }

    public function registerScope(string $level, callable $authorize): void {}

    public function registerParents(string $level, callable $parents): void {}
}
