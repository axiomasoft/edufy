<?php

declare(strict_types=1);

namespace Analytics\Tests\Support;

use Analytics\Application\Ports\Ai\AtRiskStudentsReader;
use Analytics\Application\Ports\Commerce\CreditAccountResolver;
use Analytics\Application\Ports\Commerce\CreditGateSubject;
use Analytics\Application\Ports\Moderation\SchoolModerationAnalyticsReader;
use Analytics\Application\Ports\Public\EnrollmentFunnelReader;

/**
 * C1.1: scripted answers of the foreign owners the nightly school analytics reads: ai (at-risk count, C4.2),
 * moderation (open reports, wire client), commerce (credit account, C4.1) and public (enrollment funnel). Production
 * keeps the owner adapters, which fail closed until each owner serves its operation.
 */
final class ScriptedOwnerSources implements AtRiskStudentsReader, CreditAccountResolver, EnrollmentFunnelReader, SchoolModerationAnalyticsReader
{
    public int $atRisk = 0;

    public int $openReports = 0;

    public int $pendingRequests = 0;

    public static function bind(): self
    {
        $sources = new self;
        app()->instance(AtRiskStudentsReader::class, $sources);
        app()->instance(SchoolModerationAnalyticsReader::class, $sources);
        app()->instance(CreditAccountResolver::class, $sources);
        app()->instance(EnrollmentFunnelReader::class, $sources);

        return $sources;
    }

    public function countBelowThreshold(array $studentIds, float $threshold): int
    {
        return $this->atRisk;
    }

    public function openReportCount(string $schoolId): int
    {
        return $this->openReports;
    }

    public function resolve(CreditGateSubject $subject): ?string
    {
        return null;
    }

    public function pendingRequestCount(string $schoolId): int
    {
        return $this->pendingRequests;
    }
}
