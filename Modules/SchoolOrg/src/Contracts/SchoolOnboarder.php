<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface SchoolOnboarder
{
    public function ensure(string $actorId, string $countryCode, string $regionCode, string $schoolKey, ?string $name = null): string;
}
