<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Platform\RetentionHoldFacts;
use Edufy\Kernel\Lifecycle\RetentionHoldReader;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class PlatformRetentionHoldFacts implements RetentionHoldFacts
{
    public function register(RetentionHoldReader $reader): void
    {
        throw new CapabilityUnavailable('ai.platform.retention_hold_facts.register', 'platform', 'pending:ai.platform.retention_hold_facts.register');
    }

    public function skipReason(string $modelClass, string $rowId): ?string
    {
        throw new CapabilityUnavailable('ai.platform.retention_hold_facts.skipReason', 'platform', 'pending:ai.platform.retention_hold_facts.skipReason');
    }
}
