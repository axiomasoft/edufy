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

    /**
     * @return list<string>
     */
    public function groupMemberIds(string $groupId, string $date): array;

    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public function groupMembersAmong(string $groupId, array $studentIds, string $date): array;

    /**
     * @param  list<string>  $classIds
     * @return list<string>
     */
    public function activeTeachingIds(string $studentId, array $classIds, string $startsOn, string $endsOn): array;

    public function termPeriod(string $termId): ?JournalPeriodData;

    public function yearPeriod(string $academicYearId): ?JournalPeriodData;

    public function term(string $termId): ?JournalTermData;

    /**
     * Resolve every period applicable to a teaching on an assessment date.
     * Callers must reject zero or multiple matches instead of choosing one.
     */
    public function resolveTerms(string $subjectId, string $date): JournalTermResolution;
}
