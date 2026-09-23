<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use Identity\Contracts\PlatformModerationReader;

final readonly class DenyByDefaultPlatformModerationReader implements PlatformModerationReader
{
    public function canReviewClubVetting(string $userId): bool
    {
        return false;
    }

    public function actorIdsForClubVetting(): array
    {
        return [];
    }
}
