<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Moderation\ActiveComplaintReader;

/** A2.5: moderation capability is not available in the community service until pending:C5.1; every call throws before any SQL/IO. */
final class ModerationActiveComplaintReader implements ActiveComplaintReader
{
    public function isActive(string $reportId): bool
    {
        throw new CapabilityUnavailable('community.moderation.active_complaint_reader.isActive', 'moderation', 'pending:C5.1');
    }
}
