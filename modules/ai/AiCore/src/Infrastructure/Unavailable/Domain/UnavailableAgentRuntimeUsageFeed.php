<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Usage\AgentRuntimeUsageFeedPort;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * Fail-closed default stub for external agentools execution usage metering feed.
 */
final class UnavailableAgentRuntimeUsageFeed implements AgentRuntimeUsageFeedPort
{
    public function readSchoolPeriodUsage(
        string $schoolId,
        string $fromUtc,
        string $toUtc,
        ?string $cursor = null,
        int $limit = 100,
    ): array {
        throw new CapabilityUnavailable(
            'ai.usage.agent_runtime_feed.readSchoolPeriodUsage',
            'ai',
            'agentools_integration_pending',
        );
    }
}
