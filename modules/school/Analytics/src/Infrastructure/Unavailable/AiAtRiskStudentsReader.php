<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Ai\AtRiskStudentsReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: ai capability is not available in the school service until pending:C4.2; every call throws before any SQL/IO. */
final class AiAtRiskStudentsReader implements AtRiskStudentsReader
{
    public function countBelowThreshold(array $studentIds, float $threshold): int
    {
        throw new CapabilityUnavailable('school.ai.at_risk_students_reader.countBelowThreshold', 'ai', 'pending:school.ai.at_risk_students_reader.countBelowThreshold');
    }
}
