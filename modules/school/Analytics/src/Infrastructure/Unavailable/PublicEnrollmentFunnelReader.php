<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Unavailable;

use Analytics\Application\Ports\Public\EnrollmentFunnelReader;
use Edufy\Runtime\CapabilityUnavailable;

/** Foreign capability adapter: calls refuse before IO until the owning protocol is configured. */
final class PublicEnrollmentFunnelReader implements EnrollmentFunnelReader
{
    public function pendingRequestCount(string $schoolId): int
    {
        throw new CapabilityUnavailable('school.public.enrollment_funnel_reader.pendingRequestCount', 'public', 'pending:school.public.enrollment_funnel_reader.pendingRequestCount');
    }
}
