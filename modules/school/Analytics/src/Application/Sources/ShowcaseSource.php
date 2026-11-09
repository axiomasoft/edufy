<?php

declare(strict_types=1);

namespace Analytics\Application\Sources;

use Analytics\Application\Ports\Public\EnrollmentFunnelReader;

final readonly class ShowcaseSource
{
    public function __construct(private EnrollmentFunnelReader $showcase) {}

    public function pendingEnrollmentCount(string $schoolId): int
    {
        return $this->showcase->pendingRequestCount(schoolId: $schoolId);
    }
}
