<?php

declare(strict_types=1);

namespace Analytics\Domain\Policies;

use Analytics\Application\Ports\Identity\SchoolMembershipReader;
use Analytics\Domain\Models\ParentDigest;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class ParentDigestPolicy
{
    public function __construct(
        private TenantContext $tenant,
        private SchoolMembershipReader $memberships,
    ) {}

    public function view(string $actorId, ParentDigest $digest): bool
    {
        if ($digest->parent_id === $actorId) {
            return true;
        }

        $schoolId = $digest->school_id ?? $this->tenant->key()->storedId();
        if ($schoolId === null) {
            return false;
        }

        $facts = $this->memberships->inSchool(userId: $actorId, schoolId: $schoolId);

        return in_array('director', $facts->positions, true) || in_array('admin', $facts->positions, true);
    }
}
