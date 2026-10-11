<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Moderation;

/** A2.4 consumer port (moderation capability, api since C5.1: wire client Infrastructure/Clients/Moderation): blocking teaching sanction for an author (replaces Moderation Infrastructure/Ports/ActiveTeachingSanctionLookup) */
interface TeachingSanctionLookup
{
    public function hasBlockingSanction(string $userId): bool;
}
