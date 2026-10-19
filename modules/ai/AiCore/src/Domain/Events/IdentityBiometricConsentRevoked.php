<?php

declare(strict_types=1);

namespace AiCore\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

/** Local decoder registration for the Identity-owned event; AI does not emit this fact. */
final class IdentityBiometricConsentRevoked extends DomainEvent
{
    public static function name(): string
    {
        return 'identity.biometric_consent.revoked';
    }
}
