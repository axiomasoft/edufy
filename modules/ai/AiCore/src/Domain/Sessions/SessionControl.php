<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions;

final class SessionControl
{
    /** @param array<string, mixed> $snapshot */
    public static function allows(?string $actorId, array $snapshot): bool
    {
        return $actorId !== null && is_string($snapshot['initiated_by'] ?? null)
            && hash_equals($snapshot['initiated_by'], $actorId);
    }
}
