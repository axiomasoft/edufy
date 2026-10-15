<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Identity;

/** AI's consumed membership facts from the Identity facade (School is the factual owner). */
interface SchoolMembershipReader
{
    /** @return list<string> Список для переключателя; не выбирает школу. */
    public function schoolIds(string $userId): array;

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData;
}
