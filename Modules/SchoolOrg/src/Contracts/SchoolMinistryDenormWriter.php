<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface SchoolMinistryDenormWriter
{
    public function updateMinistry(string $schoolId, string $ministryId): void;
}
