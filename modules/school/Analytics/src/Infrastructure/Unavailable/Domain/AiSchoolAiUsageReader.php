<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable\Domain;

use Analytics\Application\Ports\Ai\SchoolAiUsageReader;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * Fail-closed default stub for school/period AI usage reads until external azguard, agentools,
 * and billium packages are wired.
 */
final class AiSchoolAiUsageReader implements SchoolAiUsageReader
{
    public function readPeriod(
        string $schoolId,
        string $fromUtc,
        string $toUtc,
        ?string $actorCredential = null,
    ): array {
        throw new CapabilityUnavailable(
            'school.ai.school_ai_usage_reader.readPeriod',
            'ai',
            'agentools_billium_integration_pending',
        );
    }
}
