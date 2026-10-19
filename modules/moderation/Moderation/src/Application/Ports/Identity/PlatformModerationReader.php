<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Identity;

/** Identity consumer port: who may review club vetting; owner integration pending (the legacy moderation-side adapter read identity users and AzGuard grants directly and was removed). */
interface PlatformModerationReader
{
    public function canReviewClubVetting(string $userId): bool;

    /** @return list<string> */
    public function actorIdsForClubVetting(): array;
}
