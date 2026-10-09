<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Platform\SettingsPort;

/** A2.4: platform capability is not available in the notifications service until pending:B4.1; every call throws before any SQL/IO. */
final class PlatformSettingsPort implements SettingsPort
{
    public function resolve(string $key, array $scopeIds = []): mixed
    {
        throw new CapabilityUnavailable('notifications.platform.settings_port.resolve', 'platform', 'pending:B4.1');
    }

    public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        throw new CapabilityUnavailable('notifications.platform.settings_port.put', 'platform', 'pending:B4.1');
    }

    public function forget(string $key, string $level, ?string $scopeId, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        throw new CapabilityUnavailable('notifications.platform.settings_port.forget', 'platform', 'pending:B4.1');
    }

    public function resolveMany(array $keys, array $scopeIds = []): array
    {
        throw new CapabilityUnavailable('notifications.platform.settings_port.resolveMany', 'platform', 'pending:B4.1');
    }

    public function explain(string $key, array $scopeIds = [], bool $authoritative = false): array
    {
        throw new CapabilityUnavailable('notifications.platform.settings_port.explain', 'platform', 'pending:B4.1');
    }

    public function registerScope(string $level, callable $authorize): void
    {
        throw new CapabilityUnavailable('notifications.platform.settings_port.registerScope', 'platform', 'pending:B4.1');
    }

    public function registerParents(string $level, callable $parents): void
    {
        throw new CapabilityUnavailable('notifications.platform.settings_port.registerParents', 'platform', 'pending:B4.1');
    }
}
