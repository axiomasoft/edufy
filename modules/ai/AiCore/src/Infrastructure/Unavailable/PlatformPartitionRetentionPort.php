<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Platform\PartitionRetentionPort;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: platform capability is not available in the ai service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformPartitionRetentionPort implements PartitionRetentionPort
{
    public function purge(string $parent, CarbonImmutable $at, callable $guard): RetentionResult
    {
        throw new CapabilityUnavailable('ai.platform.partition_retention_port.purge', 'platform', 'pending:B4.2');
    }

    public function groups(string $partition): \Generator
    {
        throw new CapabilityUnavailable('ai.platform.partition_retention_port.groups', 'platform', 'pending:B4.2');
    }

    public function accountGroups(string $partition): \Generator
    {
        throw new CapabilityUnavailable('ai.platform.partition_retention_port.accountGroups', 'platform', 'pending:B4.2');
    }
}
