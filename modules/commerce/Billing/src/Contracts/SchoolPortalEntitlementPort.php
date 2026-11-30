<?php

declare(strict_types=1);

namespace Billing\Contracts;

interface SchoolPortalEntitlementPort
{
    public function allowsSchoolPortal(string $schoolId): bool;
}
