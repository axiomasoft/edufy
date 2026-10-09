<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Identity\CrisisStakeholderReader;

/** A2.4: identity capability is not available in the notifications service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityCrisisStakeholderReader implements CrisisStakeholderReader
{
    public function recipientUserIds(string $studentId, array $roles): array
    {
        throw new CapabilityUnavailable('notifications.identity.crisis_stakeholder_reader.recipientUserIds', 'identity', 'pending:B2.1');
    }
}
