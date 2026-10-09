<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Identity;

/** A2.4 consumer port (identity capability, pending:B2.1): who may review club vetting (legacy moderation-side adapter read identity users + AzGuard grants directly; removed, owner implements it in B2.1) */
interface PlatformModerationReader
{
    public function canReviewClubVetting(string $userId): bool;

    /** @return list<string> */
    public function actorIdsForClubVetting(): array;
}
