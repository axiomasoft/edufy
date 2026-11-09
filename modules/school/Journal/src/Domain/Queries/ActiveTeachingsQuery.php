<?php

declare(strict_types=1);

namespace Journal\Domain\Queries;

use Contingent\Contracts\JournalStudentReader;
use Journal\Contracts\JournalException;
use SchoolOrg\Contracts\JournalSubjectReader;

final readonly class ActiveTeachingsQuery
{
    public function __construct(
        private JournalStudentReader $students,
        private JournalSubjectReader $subjects,
    ) {}

    /** @return list<string> */
    public function ids(string $studentId, string $termId): array
    {
        $period = $this->subjects->termPeriod(termId: $termId);
        if ($period === null) {
            throw new JournalException('Учебный период недоступен.');
        }

        return $this->idsOverlapping(studentId: $studentId, startsOn: $period->startsOn, endsOn: $period->endsOn);
    }

    /**
     * Историческое преподавание за учебный год, не текущее active-членство.
     *
     * @return list<string>
     */
    public function idsForYear(string $studentId, string $academicYearId): array
    {
        $period = $this->subjects->yearPeriod(academicYearId: $academicYearId);
        if ($period === null) {
            throw new JournalException('Учебный год недоступен.');
        }

        return $this->idsOverlapping(studentId: $studentId, startsOn: $period->startsOn, endsOn: $period->endsOn);
    }

    /** @return list<string> */
    private function idsOverlapping(string $studentId, string $startsOn, string $endsOn): array
    {
        $classIds = $this->students->classIdsOverlapping(studentId: $studentId, startsOn: $startsOn, endsOn: $endsOn);

        return $this->subjects->activeTeachingIds(studentId: $studentId, classIds: $classIds, startsOn: $startsOn, endsOn: $endsOn);
    }
}
