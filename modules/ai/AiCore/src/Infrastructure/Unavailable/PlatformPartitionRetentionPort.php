<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Platform\PartitionRetentionPort;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class PlatformPartitionRetentionPort implements PartitionRetentionPort
{
    public function purge(string $parent, CarbonImmutable $at, callable $guard): RetentionResult
    {
        throw new CapabilityUnavailable('ai.platform.partition_retention_port.purge', 'platform', 'pending:ai.platform.partition_retention_port.purge');
    }

    public function groups(string $partition): \Generator
    {
        throw new CapabilityUnavailable('ai.platform.partition_retention_port.groups', 'platform', 'pending:ai.platform.partition_retention_port.groups');
    }

    public function accountGroups(string $partition): \Generator
    {
        throw new CapabilityUnavailable('ai.platform.partition_retention_port.accountGroups', 'platform', 'pending:ai.platform.partition_retention_port.accountGroups');
    }
}
