<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Moderation;

/** Local consumer copy of Moderation/Contracts/SchoolModerationAnalyticsReader (owner: moderation); disposition api (C5.1: wire client Infrastructure/Clients/Moderation). */
interface SchoolModerationAnalyticsReader
{
    public function openReportCount(string $schoolId): int;
}
