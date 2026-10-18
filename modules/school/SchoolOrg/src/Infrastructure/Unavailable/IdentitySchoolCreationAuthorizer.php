<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Application\Ports\Identity\SchoolCreationAuthorizer;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class IdentitySchoolCreationAuthorizer implements SchoolCreationAuthorizer
{
    public function assertAllowed(string $actorId, string $countryId): void
    {
        throw new CapabilityUnavailable('school.identity.school_creation_authorizer.assertAllowed', 'identity', 'pending:school.identity.school_creation_authorizer.assertAllowed');
    }
}
