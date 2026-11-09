<?php

declare(strict_types=1);

namespace Edufy\Runtime\Auth;

use Edufy\Runtime\CapabilityUnavailable;

/**
 * Online principal lookup. A miss is deny (null). The owner being unreachable throws,
 * and a previous success must not be reused.
 *
 * @phpstan-type PrincipalFacts array{account_id: string, audience: string, session_revision: int, principal_revision: int, expires_at: string}
 */
interface PrincipalDirectory
{
    /**
     * @return PrincipalFacts|null
     *
     * @throws CapabilityUnavailable when the identity owner cannot be reached
     */
    public function validate(string $actorCredential, string $audience): ?array;
}
