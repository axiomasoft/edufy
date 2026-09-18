<?php

declare(strict_types=1);

namespace Analytics\Application\Sources;

use DateTimeImmutable;
use Journal\Contracts\SchoolJournalAnalyticsReader;
use Journal\Contracts\SchoolJournalDailyMetrics;

final readonly class JournalSource
{
    public function __construct(private SchoolJournalAnalyticsReader $journal) {}

    public function dailyMetrics(string $schoolId, DateTimeImmutable $date): SchoolJournalDailyMetrics
    {
        return $this->journal->dailyMetrics(schoolId: $schoolId, date: $date);
    }
}
