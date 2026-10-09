<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

use DateTimeImmutable;

/** Local consumer copy of Journal/Contracts/StudentLessonReader (owner: school); disposition pending:C1.1 (A2.5). */
interface StudentLessonReader
{
    /**
     * @param  list<string>  $studentIds
     * @return array<string, StudentLessonReadResult>
     */
    public function forInterval(string $schoolId, array $studentIds, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): array;
}
