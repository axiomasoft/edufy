<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Settings;

final readonly class SettingsCacheKey
{
    public const TTL = 60;

    public function scope(string $key, string $level, ?string $scopeId): string
    {
        return "set:{$key}:{$level}".($scopeId === null ? '' : ":{$scopeId}");
    }

    /** @param array<string, string> $scopeIds */
    public function value(string $scopeKey, array $scopeIds, string $generation): string
    {
        ksort($scopeIds);

        return $scopeKey.':chain:'.hash('sha256', json_encode($scopeIds, JSON_THROW_ON_ERROR)).':'.$generation;
    }
}
