<?php

declare(strict_types=1);

namespace Social\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ConsentService (owner: identity); owning identity protocol unavailable. */
interface ConsentService
{
    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord;
}
