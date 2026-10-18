<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\School\JournalStudentReader;

/** A2.5: school capability is not available in the community service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolJournalStudentReader implements JournalStudentReader
{
    public function enrolled(string $studentId, string $date, ?string $classId = null): bool
    {
        throw new CapabilityUnavailable('community.school.journal_student_reader.enrolled', 'school', 'pending:community.school.journal_student_reader.enrolled');
    }

    public function enrolledAmong(array $studentIds, string $date, ?string $classId = null): array
    {
        throw new CapabilityUnavailable('community.school.journal_student_reader.enrolledAmong', 'school', 'pending:community.school.journal_student_reader.enrolledAmong');
    }

    public function classIdsOverlapping(string $studentId, string $startsOn, string $endsOn): array
    {
        throw new CapabilityUnavailable('community.school.journal_student_reader.classIdsOverlapping', 'school', 'pending:community.school.journal_student_reader.classIdsOverlapping');
    }
}
