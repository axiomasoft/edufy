<?php

declare(strict_types=1);

namespace Showcase\Contracts;

interface EnrollmentFunnelReader
{
    public function pendingRequestCount(string $schoolId): int;
}
