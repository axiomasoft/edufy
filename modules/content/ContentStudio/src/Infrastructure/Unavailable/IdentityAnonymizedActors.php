<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Identity\AnonymizedActors;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: identity capability is not available in the content service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentityAnonymizedActors implements AnonymizedActors
{
    public function firstOrCreateByEmail(string $email, string $name): string
    {
        throw new CapabilityUnavailable('content.identity.anonymized_actors.firstOrCreateByEmail', 'identity', 'pending:content.identity.anonymized_actors.firstOrCreateByEmail');
    }
}
