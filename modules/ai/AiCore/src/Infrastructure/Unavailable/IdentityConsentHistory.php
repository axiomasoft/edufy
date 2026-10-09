<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable;

use AiCore\Application\Ports\Identity\ConsentHistory;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.4: identity capability is not available in the ai service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityConsentHistory implements ConsentHistory
{
    public function revocations(string $studentId, string $type, ?string $schoolId): array
    {
        throw new CapabilityUnavailable('ai.identity.consent_history.revocations', 'identity', 'pending:B2.1');
    }

    public function synchronized(string $studentId, callable $operation): mixed
    {
        throw new CapabilityUnavailable('ai.identity.consent_history.synchronized', 'identity', 'pending:B2.1');
    }
}
