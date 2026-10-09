<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use LogicException;

/** Accepts a stored decimal and proves it is a numeric string before bcmath. */
final class DecimalString
{
    /** @return numeric-string */
    public static function of(string $value): string
    {
        self::assertDecimal($value);

        return $value;
    }

    /** @phpstan-assert numeric-string $value */
    private static function assertDecimal(string $value): void
    {
        if (preg_match('/^-?\d+(?:\.\d+)?$/', $value) !== 1) {
            throw new LogicException('Expected a decimal string.');
        }
    }
}
