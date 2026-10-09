<?php

declare(strict_types=1);

namespace Identity\Contracts;

interface PlatformModerationReader
{
    public function canReviewClubVetting(string $userId): bool;

    /** @return list<string> */
    public function actorIdsForClubVetting(): array;
}
