<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Identity;

/** Current school recipient facts through Identity; no local parent or membership reconstruction. */
interface CrisisStakeholderReader
{
    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    public function recipientUserIds(string $studentId, array $roles): array;
}
