<?php

declare(strict_types=1);

namespace Contingent\Contracts;

use DateTimeImmutable;

interface SchoolStudentReader
{
    /**
     * @return list<string>
     */
    public function activeStudentIds(string $schoolId, DateTimeImmutable $date): array;
}
