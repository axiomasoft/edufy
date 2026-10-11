<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Moderation;

/**
 * Consumer port of moderation.held_message_reports.open (C5.1; replaces Moderation Application/Reports/HeldMessageReportWriter).
 * The held message key makes the command idempotent: the same key always returns the same report.
 */
interface HeldMessageReports
{
    public function open(?string $schoolId, string $senderId, ?string $heldMessageKey = null): string;
}
