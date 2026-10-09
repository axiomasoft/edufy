<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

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
