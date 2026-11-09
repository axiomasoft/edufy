<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Profiles\PedagogicalReleaseAuthorityPort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailablePedagogicalReleaseAuthority implements PedagogicalReleaseAuthorityPort
{
    public function authorizeProfileAction(
        string $actorId,
        string $action,
        ?string $schoolId,
        string $profileId,
        string $version,
    ): array {
        throw new CapabilityUnavailable(
            'ai.profiles.release_authority',
            'identity',
            'rp1_pedagogical_release_authority_unavailable',
        );
    }
}
