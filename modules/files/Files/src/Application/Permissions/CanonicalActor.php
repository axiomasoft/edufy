<?php

declare(strict_types=1);

namespace Files\Application\Permissions;

interface CanonicalActor
{
    /** Account id from identity.principals.validate, or null when the credential is rejected. */
    public function accountId(?string $credential): ?string;
}
