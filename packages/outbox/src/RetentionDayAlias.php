<?php

declare(strict_types=1);

namespace Edufy\Outbox;

/** Snapshot-only names for existing day-valued settings; no unit conversion. */
final class RetentionDayAlias
{
    public static function forKey(string $key): string
    {
        return self::isDayKey($key) ? 'retention.'.$key.'.days' : $key;
    }

    public static function source(string $key): string
    {
        if (str_starts_with($key, 'retention.') && str_ends_with($key, '.days')) {
            $source = substr($key, strlen('retention.'), -strlen('.days'));
            if (self::isDayKey($source)) {
                return $source;
            }
        }

        return $key;
    }

    private static function isDayKey(string $key): bool
    {
        return str_ends_with($key, '_retention_days') || str_ends_with($key, '.retention_days');
    }
}
