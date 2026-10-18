<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Platform\PartitionRetentionPort;

/** A2.4: platform capability is not available in the notifications service until pending:B4.2; every call throws before any SQL/IO. */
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
