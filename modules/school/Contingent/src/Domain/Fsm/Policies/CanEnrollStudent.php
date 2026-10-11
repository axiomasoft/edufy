<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Policies;

use Contingent\Application\Ports\Identity\SchoolMembershipReader;
use Contingent\Application\Support\TypedArray;
use Contingent\Contracts\EnrollmentException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;

final readonly class CanEnrollStudent
{
    public function __construct(private SchoolMembershipReader $memberships, private TenantContext $tenant) {}

    /** @param array<string, mixed> $payload */
    public function check(?string $actorId, array $payload): bool
    {
        $schoolId = TypedArray::string($payload, 'school_id');
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($actorId === null || ! Str::isUuid($actorId) || array_intersect(['admin', 'secretary'], $this->memberships->inSchool(userId: $actorId, schoolId: $schoolId)->positions) === []) {
            throw new EnrollmentException('enrollment-policy-denied');
        }

        return true;
    }
}
