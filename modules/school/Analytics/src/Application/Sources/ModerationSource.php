<?php

declare(strict_types=1);

namespace Analytics\Application\Sources;

use Analytics\Application\Ports\Moderation\SchoolModerationAnalyticsReader;

final readonly class ModerationSource
{
    public function __construct(private SchoolModerationAnalyticsReader $moderation) {}

    public function openReportCount(string $schoolId): int
    {
        return $this->moderation->openReportCount(schoolId: $schoolId);
    }
}
