<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/**
 * C2.1 (INV-83): the school's displayed ministry is a revisioned eventual projection of Government's authority
 * (gov.school.jurisdiction_changed). It is never an authorization source. A duplicate or older revision is ignored,
 * so an out-of-order delivery cannot resurrect an old jurisdiction.
 */
interface SchoolMinistryDenormWriter
{
    /** @return bool whether the projection moved to this revision */
    public function applyJurisdiction(string $schoolId, string $ministryId, int $revision): bool;
}
