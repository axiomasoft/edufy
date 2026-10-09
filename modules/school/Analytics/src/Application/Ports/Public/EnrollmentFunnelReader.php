<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Public;

/** Local consumer copy of Showcase/Contracts/EnrollmentFunnelReader (owner: public); disposition pending:C6.1 (A2.5). */
interface EnrollmentFunnelReader
{
    public function pendingRequestCount(string $schoolId): int;
}
