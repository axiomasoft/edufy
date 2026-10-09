<?php

declare(strict_types=1);

namespace Moderation\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Moderation\Application\Ports\Platform\AuditReadFeed;

/** A2.4: platform capability is not available in the moderation service until pending:B4.1; every call throws before any SQL/IO. */
final class PlatformAuditReadFeed implements AuditReadFeed
{
    public function forAction(string $action): array
    {
        throw new CapabilityUnavailable('moderation.platform.audit_read_feed.forAction', 'platform', 'pending:B4.1');
    }
}
