<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Public;

/** Local consumer copy of Showcase/Contracts/EnrollmentFunnelReader (owner: public); owning Public enrollment protocol pending. */
interface EnrollmentFunnelReader
{
    public function pendingRequestCount(string $schoolId): int;
}
