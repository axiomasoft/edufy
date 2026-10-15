<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** C3.1: school.participants.read — students enrolled (active or academic leave) in a school, keyset-paged. */
interface SchoolParticipants
{
    /** @return array{ids: list<string>, next: string|null} throws CapabilityUnavailable when the school cannot answer */
    public function page(string $schoolId, ?string $cursor): array;
}
