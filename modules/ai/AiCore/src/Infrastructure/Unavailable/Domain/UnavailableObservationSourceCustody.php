<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Observations\ObservationSourceCustodyPort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableObservationSourceCustody implements ObservationSourceCustodyPort
{
    public function inspectSourceState(
        string $sourceKind,
        string $sourceId,
        ?string $viewerId = null,
    ): array {
        throw new CapabilityUnavailable(
            'ai.observations.source_custody',
            'community',
            'oh2_observation_source_custody_unavailable',
        );
    }
}
