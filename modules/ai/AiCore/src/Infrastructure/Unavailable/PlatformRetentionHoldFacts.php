<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Platform\RetentionHoldFacts;
use Edufy\Kernel\Lifecycle\RetentionHoldReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: platform capability is not available in the ai service until pending:B4.2; every call throws before any SQL/IO. */
final class PlatformRetentionHoldFacts implements RetentionHoldFacts
{
    public function register(RetentionHoldReader $reader): void
    {
        throw new CapabilityUnavailable('ai.platform.retention_hold_facts.register', 'platform', 'pending:B4.2');
    }

    public function skipReason(string $modelClass, string $rowId): ?string
    {
        throw new CapabilityUnavailable('ai.platform.retention_hold_facts.skipReason', 'platform', 'pending:B4.2');
    }
}
