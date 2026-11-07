<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface ReportPolicyPort
{
    /**
     * @param  array<string, mixed>  $policyInputs
     * @param  list<string>  $subjectUserIds
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     blockers: list<string>,
     *     normalized_policies: array<string, mixed>,
     *     preview_ttl_seconds: int,
     *     hold_active: bool,
     *     hold_ref: ?string,
     *     erasure_restricted_subjects: list<string>
     * }
     */
    public function validatePolicyInputs(
        string $schoolId,
        string $classId,
        string $academicYearId,
        string $termId,
        array $policyInputs,
        array $subjectUserIds = [],
    ): array;
}
