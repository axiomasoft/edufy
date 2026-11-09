<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

/** Local consumer copy of SchoolOrg/Contracts/SchoolData (owner: school); delegated locally inside cell school. */
final readonly class SchoolData
{
    public function __construct(
        public string $id,
        public string $timezone,
        public bool $isActive,
        public ?string $countryId = null,
        public ?string $regionId = null,
    ) {}
}
