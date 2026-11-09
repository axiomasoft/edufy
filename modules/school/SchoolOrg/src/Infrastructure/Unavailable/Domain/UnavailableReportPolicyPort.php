<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Contracts\ReportPolicyPort;

final readonly class UnavailableReportPolicyPort implements ReportPolicyPort
{
    public function validatePolicyInputs(
        string $schoolId,
        string $classId,
        string $academicYearId,
        string $termId,
        array $policyInputs,
        array $subjectUserIds = [],
    ): array {
        throw new CapabilityUnavailable(
            'school.report.policy',
            'school',
            'approved_report_policies_unavailable',
        );
    }
}
