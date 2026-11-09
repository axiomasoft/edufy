<?php

declare(strict_types=1);

namespace Contingent\Contracts;

/** Read-only counterpart of ApprovedStaffVerificationReader: no transaction, no locks, never usable as a mutation source. */
interface ApprovedStaffFactReader
{
    public function approvedActiveStaff(string $userId, string $schoolId): ?ApprovedStaffFact;
}
