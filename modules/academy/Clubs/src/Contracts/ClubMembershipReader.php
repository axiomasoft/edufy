<?php

declare(strict_types=1);

namespace Clubs\Contracts;

interface ClubMembershipReader
{
    public function isActiveMember(string $studentId, string $clubId): bool;

    public function belongsToSchool(string $clubId, string $schoolId): bool;
}
