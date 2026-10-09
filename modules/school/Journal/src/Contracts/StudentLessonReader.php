<?php

declare(strict_types=1);

namespace Journal\Contracts;

use DateTimeImmutable;

interface StudentLessonReader
{
    /**
     * @param  list<string>  $studentIds
     * @return array<string, StudentLessonReadResult>
     */
    public function forInterval(string $schoolId, array $studentIds, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): array;
}
