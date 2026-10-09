<?php

declare(strict_types=1);

namespace Edufy\Runtime\Auth;

use Edufy\Runtime\CapabilityUnavailable;

/** Default until the identity client exists (B2.1): fails closed with 503, never a guest/anonymous fallback. */
final class UnavailablePrincipalResolver implements PrincipalResolver
{
    public function __construct(private readonly string $owner = 'identity') {}

    public function resolve(): never
    {
        throw new CapabilityUnavailable('identity.principal.validate', $this->owner, 'B2_protocol_pending');
    }
}
