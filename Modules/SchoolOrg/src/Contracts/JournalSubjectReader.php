<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface JournalSubjectReader
{
    /**
     * @param  list<string>  $ids
     * @return array<string, JournalSubjectData>
     */
    public function subjects(array $ids): array;

    public function groupContains(string $groupId, string $studentId, string $date): bool;

    public function termContains(string $termId, string $subjectId, string $date): bool;

    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public function groupMembersAmong(string $groupId, array $studentIds, string $date): array;
}
