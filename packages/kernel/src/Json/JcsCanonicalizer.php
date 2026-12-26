<?php

declare(strict_types=1);

namespace Edufy\Kernel\Json;

use BackedEnum;
use JsonException;
use JsonSerializable;
use UnitEnum;

/**
 * Pure-PHP RFC 8785 JSON Canonicalization Scheme (JCS) encoder (S02).
 */
final class JcsCanonicalizer
{
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

    private const int MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    public function canonicalize(string $json, bool $zeroFloat = false): string
    {
        return $this->canonicalizeValue(StreamingJsonLexer::scan($json, $zeroFloat), $zeroFloat);
    }

    public function canonicalizeValue(mixed $value, bool $zeroFloat = false): string
    {
        return $this->encodeValue($value, $zeroFloat, 0);
    }

    private function encodeValue(mixed $value, bool $zeroFloat, int $depth): string
    {
        if ($depth > StreamingJsonLexer::MAX_DEPTH) {
            throw new JsonException('JSON nesting limit exceeded.');
        }
        if ($value === null || is_bool($value) || is_string($value)) {
            return json_encode($value, self::JSON_FLAGS);
        }
        if (is_int($value)) {
            if ($zeroFloat && ($value < -self::MAX_SAFE_INTEGER || $value > self::MAX_SAFE_INTEGER)) {
                throw new JsonException('Integer outside IEEE-754 safe range when zeroFloat enabled.');
            }

            return (string) $value;
        }
        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new JsonException('RFC 8785 forbids NaN and Infinity.');
            }
            if ($zeroFloat) {
                throw new JsonException('Floating-point values forbidden when zeroFloat enabled.');
            }
            if ($value === 0.0) {
                return '0';
            }

            return json_encode($value, self::JSON_FLAGS);
        }
        if ($value instanceof BackedEnum) {
            return $this->encodeValue($value->value, $zeroFloat, $depth);
        }
        if ($value instanceof UnitEnum) {
            throw new JsonException('Non-backed enums cannot be serialized to JSON.');
        }
        if ($value instanceof JsonSerializable) {
            return $this->encodeValue($value->jsonSerialize(), $zeroFloat, $depth + 1);
        }
        if ($value instanceof JsonObject) {
            return $this->encodeObject($value->members, $zeroFloat, $depth + 1);
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return '['.implode(',', array_map(fn (mixed $item): string => $this->encodeValue($item, $zeroFloat, $depth + 1), $value)).']';
            }

            return $this->encodeObject($value, $zeroFloat, $depth + 1);
        }
        if (is_object($value)) {
            return $this->encodeObject(get_object_vars($value), $zeroFloat, $depth + 1);
        }

        throw new JsonException('Unsupported PHP value type for JSON canonicalization.');
    }

    /** @param array<array-key, mixed> $entries */
    private function encodeObject(array $entries, bool $zeroFloat, int $depth): string
    {
        $members = [];
        foreach ($entries as $key => $member) {
            $name = (string) $key;
            $sortKey = mb_convert_encoding($name, 'UTF-16BE', 'UTF-8');
            $members[$sortKey] = json_encode($name, self::JSON_FLAGS).':'.$this->encodeValue($member, $zeroFloat, $depth);
        }
        ksort($members, SORT_STRING);

        return '{'.implode(',', $members).'}';
    }
}
