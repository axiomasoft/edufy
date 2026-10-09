<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Moderation;

/** Local consumer copy of Moderation/Contracts/SchoolModerationAnalyticsReader (owner: moderation); disposition pending:C5.1 (A2.5). */
interface SchoolModerationAnalyticsReader
{
    public function openReportCount(string $schoolId): int;
}
