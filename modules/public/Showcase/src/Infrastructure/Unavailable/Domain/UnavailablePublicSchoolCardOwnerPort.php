<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Showcase\Contracts\PublicSchoolCardOwnerPort;

final readonly class UnavailablePublicSchoolCardOwnerPort implements PublicSchoolCardOwnerPort
{
    public function read(
        string $schoolId,
        string $publicRef,
        int $expectedRevision,
        string $operationId,
        string $caller = 'public',
        array $extraPayload = [],
    ): array {
        throw new CapabilityUnavailable(
            'public.school.public_card',
            'school',
            'approved_public_card_envelope_and_authority_unavailable',
        );
    }

    public function snapshot(
        string $schoolId,
        ?string $cursor = null,
        int $limit = 100,
        string $caller = 'public',
    ): array {
        throw new CapabilityUnavailable(
            'public.school.public_card',
            'school',
            'approved_public_card_envelope_and_authority_unavailable',
        );
    }

    public function changes(
        string $schoolId,
        string $generation,
        int $afterRevision,
        ?string $cursor = null,
        int $limit = 100,
        string $caller = 'public',
    ): array {
        throw new CapabilityUnavailable(
            'public.school.public_card',
            'school',
            'approved_public_card_envelope_and_authority_unavailable',
        );
    }
}
