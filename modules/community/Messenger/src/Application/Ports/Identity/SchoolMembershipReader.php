<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/SchoolMembershipReader (owner: identity); owning identity protocol unavailable. */
interface SchoolMembershipReader
{
    /** @return list<string> Список для переключателя; не выбирает школу. */
    public function schoolIds(string $userId): array;

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData;

    /** @return list<string> Active staff account IDs in the current explicit school context. */
    public function activeStaffUserIds(): array;

    /** @return list<string> Active admin or director staff account IDs in the current explicit school context. */
    public function adminDirectorStaffUserIds(): array;
}
