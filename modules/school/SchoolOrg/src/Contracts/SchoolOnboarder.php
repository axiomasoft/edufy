<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

use Closure;

interface SchoolOnboarder
{
    /** @param (Closure(): void)|null $beforeCommit */
    public function ensure(
        string $actorId,
        string $countryCode,
        string $regionCode,
        string $schoolKey,
        ?string $name = null,
        ?Closure $beforeCommit = null,
    ): string;
}
