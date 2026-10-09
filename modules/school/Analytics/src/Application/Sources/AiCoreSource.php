<?php

declare(strict_types=1);

namespace Analytics\Application\Sources;

use Analytics\Application\Ports\Ai\AtRiskStudentsReader;
use Contingent\Contracts\SchoolStudentReader;
use DateTimeImmutable;

final readonly class AiCoreSource
{
    private const DEFAULT_THRESHOLD = 0.5;

    public function __construct(
        private AtRiskStudentsReader $atRisk,
        private SchoolStudentReader $students,
    ) {}

    public function atRiskStudentCount(string $schoolId, DateTimeImmutable $date): int
    {
        $studentIds = $this->students->activeStudentIds(schoolId: $schoolId, date: $date);

        return $this->atRisk->countBelowThreshold(
            studentIds: $studentIds,
            threshold: self::DEFAULT_THRESHOLD,
        );
    }
}
