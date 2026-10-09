<?php

declare(strict_types=1);

namespace Contingent\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/CrisisStakeholderReader (owner: identity); disposition pending:B2.1 (A2.5). */
interface CrisisStakeholderReader
{
    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    public function recipientUserIds(string $studentId, array $roles): array;
}
