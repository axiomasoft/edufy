<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Identity\CrisisStakeholderReader;
use Edufy\Runtime\CapabilityUnavailable;

/** Missing Identity configuration supplies no recipient facts. */
final class IdentityCrisisStakeholderReader implements CrisisStakeholderReader
{
    public function recipientUserIds(string $studentId, array $roles): array
    {
        throw new CapabilityUnavailable('ai.identity.crisis_stakeholder_reader.recipientUserIds', 'identity', 'identity_wire_not_configured');
    }
}
