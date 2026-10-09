<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/SchoolCreationAuthorizer (owner: identity); disposition pending:B2.1 (A2.5). */
interface SchoolCreationAuthorizer
{
    public function assertAllowed(string $actorId, string $countryId): void;
}
