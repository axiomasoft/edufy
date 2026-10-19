<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Ai\AtRiskStudentsReader;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class AiAtRiskStudentsReader implements AtRiskStudentsReader
{
    public function countBelowThreshold(array $studentIds, float $threshold): int
    {
        throw new CapabilityUnavailable('school.ai.at_risk_students_reader.countBelowThreshold', 'ai', 'pending:school.ai.at_risk_students_reader.countBelowThreshold');
    }
}
