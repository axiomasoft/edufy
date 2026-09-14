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
        if ($period === []) {
            throw new JournalException('Учебный период недоступен.');
        }
        $startsOn = $period['startsOn'];
        $endsOn = $period['endsOn'];
        $classIds = $this->students->classIdsOverlapping(studentId: $studentId, startsOn: $startsOn, endsOn: $endsOn);

        return $this->subjects->activeTeachingIds(studentId: $studentId, classIds: $classIds, startsOn: $startsOn, endsOn: $endsOn);
    }
}
