<?php

declare(strict_types=1);

namespace Moderation\Contracts;

interface SchoolModerationAnalyticsReader
{
    public function openReportCount(string $schoolId): int;
}
