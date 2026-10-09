<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Unavailable;

use Clubs\Application\Ports\School\StudentLessonReader;
use DateTimeImmutable;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: school capability is not available in the academy service until pending:C1.1; every call throws before any SQL/IO. */
final class SchoolStudentLessonReader implements StudentLessonReader
{
    public function forInterval(string $schoolId, array $studentIds, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): array
    {
        throw new CapabilityUnavailable('academy.school.student_lesson_reader.forInterval', 'school', 'pending:C1.1');
    }
}
