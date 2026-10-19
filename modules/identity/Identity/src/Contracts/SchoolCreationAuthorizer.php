<?php

declare(strict_types=1);

namespace Identity\Contracts;

interface SchoolCreationAuthorizer
{
    public function assertAllowed(string $actorId, string $countryId): void;
}
