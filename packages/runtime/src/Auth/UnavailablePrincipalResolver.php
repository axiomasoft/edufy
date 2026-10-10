<?php

declare(strict_types=1);

namespace Edufy\Runtime\Auth;

use Edufy\Runtime\CapabilityUnavailable;

/** Explicit fail-closed resolver. The bound resolver is OnlinePrincipalResolver. */
final class UnavailablePrincipalResolver implements PrincipalResolver
{
    public function __construct(private readonly string $owner = 'identity') {}

    public function resolve(): never
    {
        throw new CapabilityUnavailable('identity.principal.validate', $this->owner, 'identity_unreachable');
    }
}
