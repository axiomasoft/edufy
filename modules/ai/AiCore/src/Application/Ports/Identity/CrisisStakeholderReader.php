<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Identity;

/** Current School recipient facts served by the Identity facade; an unanswered read stays unavailable. */
interface CrisisStakeholderReader
{
    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    public function recipientUserIds(string $studentId, array $roles): array;
}
