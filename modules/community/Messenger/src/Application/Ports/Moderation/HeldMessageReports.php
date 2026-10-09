<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Moderation;

/** A2.5 consumer port (moderation capability, pending:C5.1): open a moderation report for a held message (replaces Moderation Application/Reports/HeldMessageReportWriter) */
interface HeldMessageReports
{
    public function open(?string $schoolId, string $senderId): string;
}
