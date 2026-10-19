<?php

declare(strict_types=1);

namespace Identity\Application\Ports\School;

/** School owns enrolled-subject crisis recipients; this consumer port preserves the Identity wire facade. */
interface CrisisStakeholderReader
{
    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    public function recipientUserIds(string $studentId, array $roles): array;
}
