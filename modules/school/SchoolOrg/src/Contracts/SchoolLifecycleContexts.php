<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/**
 * C1.1: the school service walks its own tenant contexts for owner-local retention and erasure (B4.2: each owner
 * removes or retains its own rows). The platform context runs first, then every school of org_schools.
 */
interface SchoolLifecycleContexts
{
    /** @param callable(): void $operation */
    public function forEachContext(callable $operation): void;

    /** @return list<string> every school id of org_schools, read in the platform context */
    public function schoolIds(): array;
}
