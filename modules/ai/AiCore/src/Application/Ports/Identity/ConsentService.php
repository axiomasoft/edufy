<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Identity;

/** Consumer read port. Identity owns consent mutations; AI has no production consent-write callsite. */
interface ConsentService
{
    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord;

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord;

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool;
}
