<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Application\Ports\Identity\SchoolCreationAuthorizer;

/** A2.5: identity capability is not available in the school service until pending:B2.1; every call throws before any SQL/IO. */
final class IdentitySchoolCreationAuthorizer implements SchoolCreationAuthorizer
{
    public function assertAllowed(string $actorId, string $countryId): void
    {
        throw new CapabilityUnavailable('school.identity.school_creation_authorizer.assertAllowed', 'identity', 'pending:school.identity.school_creation_authorizer.assertAllowed');
    }
}
