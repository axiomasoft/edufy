<?php

declare(strict_types=1);

namespace AiCore\Contracts\ParentProgress;

/**
 * External azguard guardian-child-purpose visibility and personal_data consent authority port (I15).
 * ParentLink.consent_given and staff roles are never treated as guardianship or personal_data consent.
 */
interface GuardianProgressAuthorityPort
{
    /**
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     visibility_revision: int,
     *     personal_data_consent_granted: bool,
     *     erasure_or_hold_blocked: bool
     * }
     */
    public function authorizeGuardianProgressRead(
        string $guardianId,
        string $childId,
        string $schoolId,
        string $purpose = 'ai.parent_progress.read',
    ): array;
}
