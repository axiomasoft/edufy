<?php

declare(strict_types=1);

namespace Social\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ConsentHistory (owner: identity); owning identity protocol unavailable. */
interface ConsentHistory
{
    /** @return list<ConsentRecord> One record per revoke episode, including unresolved historical episodes. */
    public function revocations(string $studentId, string $type, ?string $schoolId): array;

    /** @template T
     * @param  callable(): T  $operation
     * @return T
     */
    public function synchronized(string $studentId, callable $operation): mixed;
}
