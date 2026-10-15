<?php

declare(strict_types=1);

namespace Contingent\Contracts;

/** Existing School-owned crisis recipient facts; legal relationships are read from Identity. */
interface CrisisStakeholderReader
{
    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    public function recipientUserIds(string $studentId, array $roles): array;
}
