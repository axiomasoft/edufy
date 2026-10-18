<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Platform\PartitionRetentionPort;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class PlatformPartitionRetentionPort implements PartitionRetentionPort
{
    public function purge(string $parent, CarbonImmutable $at, callable $guard): RetentionResult
    {
        throw new CapabilityUnavailable('notifications.platform.partition_retention_port.purge', 'platform', 'pending:notifications.platform.partition_retention_port.purge');
    }

    public function groups(string $partition): \Generator
    {
        throw new CapabilityUnavailable('notifications.platform.partition_retention_port.groups', 'platform', 'pending:notifications.platform.partition_retention_port.groups');
    }

    public function accountGroups(string $partition): \Generator
    {
        throw new CapabilityUnavailable('notifications.platform.partition_retention_port.accountGroups', 'platform', 'pending:notifications.platform.partition_retention_port.accountGroups');
    }
}
