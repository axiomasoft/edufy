<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Public\EnrollmentFunnelReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: public capability is not available in the school service until pending:C6.1; every call throws before any SQL/IO. */
final class PublicEnrollmentFunnelReader implements EnrollmentFunnelReader
{
    public function pendingRequestCount(string $schoolId): int
    {
        throw new CapabilityUnavailable('school.public.enrollment_funnel_reader.pendingRequestCount', 'public', 'pending:school.public.enrollment_funnel_reader.pendingRequestCount');
    }
}
