<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/SchoolCreationAuthorizer (owner: identity); owning Identity protocol pending. */
interface SchoolCreationAuthorizer
{
    public function assertAllowed(string $actorId, string $countryId): void;
}
