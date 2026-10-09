<?php

declare(strict_types=1);

namespace Social\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ConsentHistory (owner: identity); disposition pending:B2.1 (A2.5). */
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
