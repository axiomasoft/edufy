<?php

declare(strict_types=1);

namespace Identity\Domain\Events;

use Edufy\Kernel\Events\DomainEvent;

final class BiometricConsentRevoked extends DomainEvent
{
    public static function name(): string
    {
        return 'identity.biometric_consent.revoked';
    }
}
