<?php

declare(strict_types=1);

namespace Edufy\Kernel\Money;

use InvalidArgumentException;

final class ZeroFloatAssertion
{
    public static function assertNoFloats(mixed $value, string $path = '$'): void
    {
        if (is_float($value)) {
            throw new InvalidArgumentException(sprintf('Floating-point value forbidden at %s (S02/S17).', $path));
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                self::assertNoFloats($v, $path.'.'.$k);
            }
        }
    }
}
