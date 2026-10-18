<?php

declare(strict_types=1);

namespace Social\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Social\Application\Ports\Identity\ConsentHistory;

/** A2.5: identity capability is not available in the community service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityConsentHistory implements ConsentHistory
{
    public function revocations(string $studentId, string $type, ?string $schoolId): array
    {
        throw new CapabilityUnavailable('community.identity.consent_history.revocations', 'identity', 'pending:community.identity.consent_history.revocations');
    }

    public function synchronized(string $studentId, callable $operation): mixed
    {
        throw new CapabilityUnavailable('community.identity.consent_history.synchronized', 'identity', 'pending:community.identity.consent_history.synchronized');
    }
}
