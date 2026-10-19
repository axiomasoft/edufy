<?php

declare(strict_types=1);

namespace Journal\Contracts;

final readonly class SchoolJournalDailyMetrics
{
    public function __construct(
        public ?string $attendanceRate,
        public ?string $avgMark,
    ) {}
}
