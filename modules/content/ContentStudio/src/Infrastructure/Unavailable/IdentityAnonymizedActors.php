<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Identity\AnonymizedActors;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentityAnonymizedActors implements AnonymizedActors
{
    public function firstOrCreateByEmail(string $email, string $name): string
    {
        throw new CapabilityUnavailable('content.identity.anonymized_actors.firstOrCreateByEmail', 'identity', 'pending:content.identity.anonymized_actors.firstOrCreateByEmail');
    }
}
