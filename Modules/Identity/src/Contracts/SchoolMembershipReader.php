<?php

declare(strict_types=1);

namespace Identity\Contracts;

interface SchoolMembershipReader
{
    /** Список для переключателя; не выбирает школу. @return list<string> */
    public function schoolIds(string $userId): array;

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData;

    /** @return list<string> Active staff account IDs in the current explicit school context. */
    public function activeStaffUserIds(): array;
}
