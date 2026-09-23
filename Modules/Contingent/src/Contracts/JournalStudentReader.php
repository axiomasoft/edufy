<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface JournalStudentReader
{
    public function enrolled(string $studentId, string $date, ?string $classId = null): bool;

    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public function enrolledAmong(array $studentIds, string $date, ?string $classId = null): array;

    /** @return list<string> */
    public function classIdsOverlapping(string $studentId, string $startsOn, string $endsOn): array;
}
