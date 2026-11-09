<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface ClassTeachingReader
{
    public function teaches(string $userId, string $classId): bool;
}
