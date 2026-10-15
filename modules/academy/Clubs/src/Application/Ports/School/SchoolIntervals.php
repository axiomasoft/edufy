<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

use DateTimeImmutable;

/** C3.1: school.intervals.check — per student interval, whether the school has a protected lesson overlapping it. */
interface SchoolIntervals
{
    /**
     * @param  list<array{student_id: string, starts_at: DateTimeImmutable, ends_at: DateTimeImmutable}>  $intervals  at most 100
     * @return list<bool> overlaps, in the order of $intervals; throws CapabilityUnavailable when the school cannot answer
     */
    public function overlaps(string $schoolId, array $intervals): array;
}
