<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Machines;

use InvalidArgumentException;

/** Normalizes untyped state-machine rows into the array shape domain methods require. */
final class MarketRow
{
    /** @return array<string, mixed> */
    public static function of(mixed $row): array
    {
        if (! is_array($row)) {
            throw new InvalidArgumentException('Machine row must be an array.');
        }

        $normalized = [];
        foreach ($row as $key => $value) {
            $normalized[is_int($key) ? (string) $key : $key] = $value;
        }

        return $normalized;
    }

    public static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
