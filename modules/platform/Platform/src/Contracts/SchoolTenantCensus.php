<?php

declare(strict_types=1);

namespace Platform\Contracts;

/** Prepared owner inventory, independent of LifecycleSchoolDirectory and all destructive execution. */
interface SchoolTenantCensus
{
    /**
     * Buffer a bounded census and explicitly revalidate its terminal proof before returning any rows.
     * Reuse censusId when explicitly retrying a lost initial response. Failure discards the entire buffer.
     *
     * @return array{tenants: list<array{id: string, is_active: bool}>, census_id: string, generation: string, count: int, digest: string, complete: true, next_cursor: null, proof: string, limit: int}
     */
    public function collect(string $censusId, int $limit = 1000): array;

    /** Recheck a collected census against the owner now; this does not freeze future owner writes. */
    public function revalidate(array $census): void;
}
