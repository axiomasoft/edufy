<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Application\Ports\Identity\CrisisStakeholderReader;

/** Missing configured Identity endpoint; never reconstruct current parent authority locally. */
final class IdentityCrisisStakeholderReader implements CrisisStakeholderReader
{
    public function recipientUserIds(string $studentId, array $roles): array
    {
        throw new CapabilityUnavailable('notifications.identity.crisis_stakeholder_reader.recipientUserIds', 'identity', 'identity_wire_not_configured');
    }
}
