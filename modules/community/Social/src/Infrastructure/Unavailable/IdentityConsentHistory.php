<?php

declare(strict_types=1);

namespace Social\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Social\Application\Ports\Identity\ConsentHistory;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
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
