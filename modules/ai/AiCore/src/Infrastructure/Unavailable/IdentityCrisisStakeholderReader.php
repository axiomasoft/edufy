<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Identity\CrisisStakeholderReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: identity capability is not available in the ai service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityCrisisStakeholderReader implements CrisisStakeholderReader
{
    public function recipientUserIds(string $studentId, array $roles): array
    {
        throw new CapabilityUnavailable('ai.identity.crisis_stakeholder_reader.recipientUserIds', 'identity', 'pending:B2.1');
    }
}
