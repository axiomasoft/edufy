<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Moderation\SchoolModerationAnalyticsReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: moderation capability is not available in the school service until pending:C5.1; every call throws before any SQL/IO. */
final class ModerationSchoolModerationAnalyticsReader implements SchoolModerationAnalyticsReader
{
    public function openReportCount(string $schoolId): int
    {
        throw new CapabilityUnavailable('school.moderation.school_moderation_analytics_reader.openReportCount', 'moderation', 'pending:C5.1');
    }
}
