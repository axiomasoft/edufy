<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Moderation\TeachingSanctionLookup;

/** A2.4: moderation capability is not available in the commerce service until pending:C5.1; every call throws before any SQL/IO. */
final class ModerationTeachingSanctionLookup implements TeachingSanctionLookup
{
    public function hasBlockingSanction(string $userId): bool
    {
        throw new CapabilityUnavailable('commerce.moderation.teaching_sanction_lookup.hasBlockingSanction', 'moderation', 'pending:C5.1');
    }
}
