<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/PlatformModerationReader (owner: identity); disposition pending:B2.1 (A2.4). */
interface PlatformModerationReader
{
    public function canReviewClubVetting(string $userId): bool;

    /** @return list<string> */
    public function actorIdsForClubVetting(): array;
}
