<?php

declare(strict_types=1);

namespace Edufy\Wire\Server;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use stdClass;

/** RFC 8785 canonical JSON. JSON objects must retain their stdClass representation. */
final class JsonCanonicalizer
{
    public static function parseStrict(string $rawJson, ?string &$duplicatePointer = null): mixed
    {
        $duplicatePointer = null;
        $value = json_decode($rawJson, false, 512, JSON_THROW_ON_ERROR);
        // The native parser validated syntax, depth, UTF-8 and surrogate pairs. Walk the
        // original tokens because decoded objects have already lost repeated member names.
        $offset = 0;
        $path = [];
        self::scanValue($rawJson, $offset, $path, $duplicatePointer);

        return $value;
    }

    private static function scanValue(string $json, int &$offset, array &$path, ?string &$duplicatePointer): void
    {
        $offset += strspn($json, " \t\r\n", $offset);
        $first = $json[$offset];
        if ($first === '"') {
            self::skipString($json, $offset);

            return;
        }
        if ($first !== '{' && $first !== '[') {
            $length = strcspn($json, ",}] \t\r\n", $offset);
            // json_decode accepts out-of-range exponents as INF.
            if (($first === '-' || ctype_digit($first)) && ! is_finite((float) substr($json, $offset, $length))) {
                throw new JsonException('Non-finite JSON number.');
            }
            $offset += $length;

            return;
        }

        $object = $first === '{';
        $end = $object ? '}' : ']';
        $seen = [];
        $index = 0;
        ++$offset;
        $offset += strspn($json, " \t\r\n", $offset);
        while ($json[$offset] !== $end) {
            if ($object) {
                $start = $offset;
                self::skipString($json, $offset);
                $key = json_decode(substr($json, $start, $offset - $start), flags: JSON_THROW_ON_ERROR);
                $path[] = $key;
                if (isset($seen[$key])) {
                    $duplicatePointer = '/'.implode('/', array_map(
                        static fn ($part) => str_replace(['~', '/'], ['~0', '~1'], (string) $part), $path,
                    ));
                    throw new InvalidArgumentException('Duplicate JSON object key.');
                }
                $seen[$key] = true;
                $offset += strspn($json, " \t\r\n", $offset) + 1; // colon
            } else {
                $path[] = $index++;
            }
            self::scanValue($json, $offset, $path, $duplicatePointer);
            array_pop($path);
            $offset += strspn($json, " \t\r\n", $offset);
            if ($json[$offset] === ',') {
                ++$offset;
                $offset += strspn($json, " \t\r\n", $offset);
            }
        }
        ++$offset;
    }

    private static function skipString(string $json, int &$offset): void
    {
        ++$offset;
        $offset += strcspn($json, '"\\', $offset);
        while ($json[$offset] === '\\') {
            $offset += 2;
            $offset += strcspn($json, '"\\', $offset);
        }
        ++$offset;
    }

    public static function canonicalize(mixed $value): string
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            uksort($properties, self::compareUtf16(...));
            $members = [];
            foreach ($properties as $name => $member) {
                $members[] = self::canonicalize((string) $name).':'.self::canonicalize($member);
            }

            return '{'.implode(',', $members).'}';
        }
        if (is_array($value)) {
            if (! array_is_list($value)) {
                throw new InvalidArgumentException('JCS requires stdClass for JSON objects, not associative PHP arrays.');
            }

            return '['.implode(',', array_map(self::canonicalize(...), $value)).']';
        }
        if (is_float($value)) {
            return self::number($value);
        }
        if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException('Invalid UTF-8 string.');
        }
        if (! is_scalar($value) && $value !== null) {
            throw new InvalidArgumentException('Unsupported JSON value.');
        }

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    private static function compareUtf16(string $a, string $b): int
    {
        return strcmp(mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'), mb_convert_encoding($b, 'UTF-16BE', 'UTF-8'));
    }

    private static function number(float $value): string
    {
        if (! is_finite($value)) {
            throw new InvalidArgumentException('Non-finite float is not valid in JCS.');
        }
        if ($value == 0.0) {
            return '0';
        }

        // PHP dtoa supplies the shortest round-trippable digits in precision mode -1.
        $precision = ini_get('serialize_precision');
        if ($precision !== '-1' && ini_set('serialize_precision', '-1') === false) {
            throw new RuntimeException('JCS requires shortest-roundtrip float serialization.');
        }
        try {
            $decimal = json_encode(abs($value), JSON_THROW_ON_ERROR);
        } finally {
            if ($precision !== '-1') {
                ini_set('serialize_precision', $precision);
            }
        }
        [$mantissa, $exponent] = array_pad(explode('e', $decimal), 2, '0');
        [$whole, $fraction] = array_pad(explode('.', $mantissa), 2, '');
        $digits = $whole.$fraction;
        $significant = ltrim($digits, '0');
        // Decimal point position relative to the first significant digit.
        $point = strlen($whole) + (int) $exponent - (strlen($digits) - strlen($significant));
        $digits = rtrim($significant, '0');
        $sign = $value < 0 ? '-' : '';

        if ($point > 0 && $point <= 21) {
            if ($point >= strlen($digits)) {
                return $sign.str_pad($digits, $point, '0');
            }

            return $sign.substr($digits, 0, $point).'.'.substr($digits, $point);
        }
        if ($point > -6 && $point <= 0) {
            return $sign.'0.'.str_repeat('0', -$point).$digits;
        }

        return $sign.$digits[0].(strlen($digits) > 1 ? '.'.substr($digits, 1) : '')
            .'e'.($point > 0 ? '+' : '').($point - 1);
    }
}
