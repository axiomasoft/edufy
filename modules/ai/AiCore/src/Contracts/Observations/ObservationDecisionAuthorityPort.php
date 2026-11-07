<?php

declare(strict_types=1);

namespace AiCore\Contracts\Observations;

/**
 * OH1, OH3, OH4, OH9: External azguard decision-maker authority, school/private context isolation,
 * sensitivity & retention policy, and legal hold check port.
 */
interface ObservationDecisionAuthorityPort
{
    /**
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     actor_id: string,
     *     context_kind: 'school'|'private',
     *     school_id: ?string,
     *     under_legal_hold: bool,
     *     authority_revision: int
     * }
     */
    public function authorizeObservationDecision(
        string $actorId,
        string $learnerId,
        string $contextKind,
        ?string $schoolId,
        string $action,
    ): array;
}
