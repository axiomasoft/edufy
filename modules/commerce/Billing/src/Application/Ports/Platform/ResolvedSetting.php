<?php

declare(strict_types=1);

namespace Billing\Application\Ports\Platform;

use LogicException;

/** A2.4: local copy of the pure Platform/Support/ResolvedSetting value helper (no IO); disposition local. */
final class ResolvedSetting
{
    public static function string(mixed $value, string $key): string
    {
        if (! is_string($value)) {
            throw new LogicException("Setting {$key} must resolve to a string.");
        }

        return $value;
    }

    public static function int(mixed $value, string $key): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new LogicException("Setting {$key} must resolve to an integer.");
    }

    public static function bool(mixed $value, string $key): bool
    {
        if (! is_bool($value)) {
            throw new LogicException("Setting {$key} must resolve to a boolean.");
        }

        return $value;
    }
}
