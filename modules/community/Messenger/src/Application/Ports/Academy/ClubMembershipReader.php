<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Academy;

/** Local consumer copy of Clubs/Contracts/ClubMembershipReader (owner: academy); disposition pending:C3.1 (A2.5). */
interface ClubMembershipReader
{
    public function isActiveMember(string $studentId, string $clubId): bool;

    public function belongsToSchool(string $clubId, string $schoolId): bool;
}
