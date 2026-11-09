<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\School;

/** Current School recipient facts; an unanswered read stays unavailable. */
interface CrisisStakeholderReader
{
    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    public function recipientUserIds(string $studentId, array $roles): array;
}
