<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ConsentHistory (owner: identity); revocations over Identity wire (C4.2). No callback crosses the boundary. */
interface ConsentHistory
{
    /** @return list<ConsentRecord> One record per revoke episode, including unresolved historical episodes. */
    public function revocations(string $studentId, string $type, ?string $schoolId): array;
}
