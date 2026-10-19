<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface SchoolReader
{
    public function get(string $schoolId): ?SchoolData;
}
