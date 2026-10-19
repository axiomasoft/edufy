<?php

declare(strict_types=1);

namespace Analytics\Domain\Policies;

use Analytics\Application\Ports\Identity\SchoolMembershipReader;
use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class SchoolAnalyticsPolicy
{
    public function __construct(
        private TenantContext $tenant,
        private SchoolMembershipReader $memberships,
    ) {}

    public function view(string $actorId, SchoolAnalyticsDaily $row): bool
    {
        $schoolId = $row->school_id;
        if ($this->tenant->key()->storedId() !== null && $this->tenant->key()->storedId() !== $schoolId) {
            return false;
        }

        $facts = $this->memberships->inSchool(userId: $actorId, schoolId: $schoolId);

        return in_array('director', $facts->positions, true) || in_array('admin', $facts->positions, true);
    }
}
