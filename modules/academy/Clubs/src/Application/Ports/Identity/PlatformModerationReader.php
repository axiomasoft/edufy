<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/PlatformModerationReader (owner: identity); disposition pending:B2.1 (A2.5). */
interface PlatformModerationReader
{
    public function canReviewClubVetting(string $userId): bool;

    /** @return list<string> */
    public function actorIdsForClubVetting(): array;
}
