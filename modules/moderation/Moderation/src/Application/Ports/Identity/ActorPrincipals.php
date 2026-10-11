<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Identity;

use Edufy\Runtime\CapabilityUnavailable;

/** C5.1: the canonical account behind an opaque actor credential (identity.principals.validate, audience moderation). */
interface ActorPrincipals
{
    /**
     * Account id, or null when Identity rejects the credential.
     *
     * @throws CapabilityUnavailable when Identity cannot answer (an outage is never an account)
     */
    public function accountId(string $credential): ?string;
}
