<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Contracts\PublicCardAuthorityPort;

final readonly class UnavailablePublicCardAuthorityPort implements PublicCardAuthorityPort
{
    public function authorizePublicCardMutation(
        string $actorId,
        string $schoolId,
        string $action,
        array $credentialEnvelope = [],
    ): array {
        throw new CapabilityUnavailable(
            'school.public_card.authority',
            'school',
            'approved_public_card_envelope_and_authority_unavailable',
        );
    }

    public function verifyCommitTimeAuthority(
        string $actorId,
        string $schoolId,
        string $action,
        int $expectedGrantRevision,
    ): array {
        throw new CapabilityUnavailable(
            'school.public_card.authority',
            'school',
            'approved_public_card_envelope_and_authority_unavailable',
        );
    }
}
