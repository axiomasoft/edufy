<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface SchoolReader
{
    /** @return array<string, mixed>|null */
    public function get(string $schoolId): ?array;
}
