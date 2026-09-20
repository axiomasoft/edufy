<?php

declare(strict_types=1);

namespace Journal\Contracts;

use DateTimeImmutable;

interface ParentDigestReader
{
    public function openDisputeCount(string $studentId, ?string $schoolId): int;

    public function pendingHomeworkCount(string $studentId, ?string $schoolId): int;

    public function markTimestamp(string $markId): ?DateTimeImmutable;

    /**
     * @param  list<string>  $markIds
     * @return array<string, ?DateTimeImmutable>
     */
    public function markTimestamps(array $markIds): array;

    /**
     * @return list<string>
     */
    public function markIdsForStudent(string $studentId, ?string $schoolId): array;
}
