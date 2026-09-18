<?php

declare(strict_types=1);

namespace Journal\Contracts;

use DateTimeImmutable;

interface SchoolJournalAnalyticsReader
{
    public function dailyMetrics(string $schoolId, DateTimeImmutable $date): SchoolJournalDailyMetrics;
}
