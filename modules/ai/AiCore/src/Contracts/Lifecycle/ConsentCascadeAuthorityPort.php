<?php

declare(strict_types=1);

namespace AiCore\Contracts\Lifecycle;

/**
 * LD4 & LD6: External azguard consent ceiling, derivative subject map, and legal hold/review authority port (I23).
 */
interface ConsentCascadeAuthorityPort
{
    /**
     * @return array{
     *     effective_state: 'revoked'|'regranted_newer',
     *     current_consent_revision: int,
     *     under_legal_hold: bool,
     *     human_tombstone_reviewed: bool
     * }
     */
    public function verifyConsentCeilingAndHolds(
        string $studentId,
        ?string $schoolId,
        int $revocationRevision,
    ): array;
}
