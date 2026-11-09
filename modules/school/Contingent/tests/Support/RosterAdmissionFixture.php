<?php

declare(strict_types=1);

namespace Contingent\Tests\Support;

use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;

/** Explicit fixture, not production principal/permission/policy qualification. */
final class RosterAdmissionFixture implements AttendanceRosterReadAdmission
{
    public array $calls = [];

    public bool $denied = false;

    public function assertCurrent(string $actorId, ClassTermContext $context): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Admission must run outside SQL transactions.');
        }
        $this->calls[] = [$actorId, $context->revision];
        if ($this->denied) {
            throw new LogicException('fixture_current_report_authority_denied');
        }
    }
}
