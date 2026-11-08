<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Observations\ObservationDecisionAuthorityPort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableObservationDecisionAuthority implements ObservationDecisionAuthorityPort
{
    public function authorizeObservationDecision(
        string $actorId,
        string $learnerId,
        string $contextKind,
        ?string $schoolId,
        string $action,
    ): array {
        throw new CapabilityUnavailable(
            'ai.observations.decision_authority',
            'identity',
            'oh1_observation_decision_authority_unavailable',
        );
    }
}
