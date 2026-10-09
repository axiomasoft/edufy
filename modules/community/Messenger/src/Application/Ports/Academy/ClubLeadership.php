<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Academy;

/** Local consumer copy of Clubs/Contracts/ClubLeadership (owner: academy); disposition pending:C3.1 (A2.5). */
interface ClubLeadership
{
    public function canLead(string $userId, string $clubId): bool;
}
