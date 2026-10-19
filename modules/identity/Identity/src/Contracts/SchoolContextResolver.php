<?php

declare(strict_types=1);

namespace Identity\Contracts;

interface SchoolContextResolver
{
    public function resolve(string $userId, ?string $explicitSchoolId): string;

    /** @return list<string> */
    public function availableSchools(string $userId): array;

    public function runForSchool(string $userId, string $schoolId, callable $operation): mixed;
}
