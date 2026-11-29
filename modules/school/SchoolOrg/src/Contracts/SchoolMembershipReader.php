<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface SchoolMembershipReader
{
    /** @return list<string> */
    public function schoolIds(string $userId): array;

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData;

    /** @return list<string> */
    public function activeStaffUserIds(): array;

    /** @return list<string> */
    public function adminDirectorStaffUserIds(): array;
}
