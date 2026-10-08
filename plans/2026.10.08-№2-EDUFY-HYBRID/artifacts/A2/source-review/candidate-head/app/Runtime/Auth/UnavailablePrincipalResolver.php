<?php

declare(strict_types=1);

namespace App\Runtime\Auth;

use App\Runtime\CapabilityUnavailable;

final class UnavailablePrincipalResolver implements PrincipalResolver
{
    public function resolve(): never
    {
        throw new CapabilityUnavailable('identity.principal.validate', 'identity', 'B2_protocol_pending');
    }
}
