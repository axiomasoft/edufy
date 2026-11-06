<?php

declare(strict_types=1);

namespace Journal\Tests\Support;

use Illuminate\Support\Facades\DB;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\SessionInventoryUnavailable;

/** Explicit positive test fixture; never production principal/report/policy qualification. */
final class SessionAdmissionFixture implements AttendanceSessionReadAdmission
{
    public int $calls = 0;

    public bool $denied = false;

    public function assertCurrent(string $actorId, ClassTermContext $context): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Admission inside SQL transaction.');
        }
        $this->calls++;
        if ($this->denied) {
            throw new SessionInventoryUnavailable('fixture_session_authority_denied');
        }
    }
}
