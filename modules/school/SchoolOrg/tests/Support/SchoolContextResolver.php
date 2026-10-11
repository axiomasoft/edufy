<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use Contingent\Contracts\SchoolMembershipReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use LogicException;

/**
 * C1.1: the explicit school context of a school actor in module tests. Identity's resolver (B2) authenticates the
 * account; inside the school service the actor's school comes from the school-owned membership facts, then the
 * operation runs in that school's tenant. A school the actor is not a member of is refused, as before.
 */
final readonly class SchoolContextResolver
{
    public function __construct(private TenantContext $tenant, private SchoolMembershipReader $memberships) {}

    /** @return list<string> */
    public function availableSchools(string $userId): array
    {
        return $this->tenant->runFor(TenantKey::platform(), fn (): array => $this->memberships->schoolIds(userId: $userId));
    }

    public function runForSchool(string $userId, string $schoolId, callable $operation): mixed
    {
        $schools = $this->availableSchools($userId);
        if (! in_array($schoolId, $schools, true)) {
            throw new LogicException('school-membership-required');
        }

        return $this->tenant->runFor(new TenantKey('school', $schoolId), $operation);
    }
}
