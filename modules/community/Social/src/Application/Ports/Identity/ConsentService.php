<?php

declare(strict_types=1);

namespace Social\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ConsentService (owner: identity); owning identity protocol unavailable. */
interface ConsentService
{
    public function grant(ConsentRequest $request): ConsentRecord;

    public function revoke(ConsentRequest $request): ConsentRecord;

    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord;

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord;

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool;
}
