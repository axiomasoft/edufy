<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/**
 * External azguard guardian-child-purpose visibility protocol port (I15).
 * ParentLink.consent_given and teacher/homeroom roles are never accepted as implicit guardianship or personal_data consent.
 */
interface ParentProgressVisibilityPort
{
    /**
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     visibility_revision: int,
     *     class_ids: list<string>,
     *     consent_verified?: bool
     * }
     */
    public function authorizeParentProgressScope(
        string $guardianId,
        string $childId,
        string $schoolId,
        string $purpose = 'school.parent_progress.read',
    ): array;
}
