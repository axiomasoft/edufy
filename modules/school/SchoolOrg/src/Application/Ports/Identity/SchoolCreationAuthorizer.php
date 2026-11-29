<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Ports\Identity;

/** School asks Identity to evaluate school.create for the actor in the selected country. */
interface SchoolCreationAuthorizer
{
    public function assertAllowed(string $actorId, string $countryId): void;
}
