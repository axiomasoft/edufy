<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface ApprovedStaffVerificationReader
{
    public function forUserInSchool(string $userId, string $schoolId): ?ApprovedStaffVerificationData;
}
