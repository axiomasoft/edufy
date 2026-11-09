<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\GroupMembershipIntervalsUnavailable;

/** Synthetic admission only; does not qualify a production principal or approved policy. */
final class GroupMembershipAdmissionFixture implements AttendanceGroupMembershipReadAdmission
{
    public bool $allowed = true;

    public array $calls = [];

    public function assertCurrent(string $actorId, ClassTermContext $context): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Admission must run outside SQL transactions.');
        }
        $this->calls[] = [$actorId, $context->revision];
        if (! $this->allowed) {
            throw new GroupMembershipIntervalsUnavailable('fixture_group_membership_denied');
        }
    }
}
