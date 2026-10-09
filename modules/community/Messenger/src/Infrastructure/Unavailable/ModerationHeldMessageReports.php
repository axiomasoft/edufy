<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Moderation\HeldMessageReports;

/** A2.5: moderation capability is not available in the community service until pending:C5.1; every call throws before any SQL/IO. */
final class ModerationHeldMessageReports implements HeldMessageReports
{
    public function open(?string $schoolId, string $senderId): string
    {
        throw new CapabilityUnavailable('community.moderation.held_message_reports.open', 'moderation', 'pending:C5.1');
    }
}
