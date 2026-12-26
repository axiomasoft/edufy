<?php

declare(strict_types=1);

namespace Edufy\Kernel\Json;

use JsonException;

/**
 * Strict JSON lexer rejecting duplicate keys, NUL-prefixed keys, excessive depth, and optional floats (S02).
 */
final class StreamingJsonLexer
{
    public const int MAX_DEPTH = 511;

    public static function scan(string $json, bool $zeroFloat = false): mixed
    {
        $len = strlen($json);
        $pos = 0;
        self::skipWs($json, $pos, $len);
        $value = self::readValue($json, $pos, $len, 0, $zeroFloat);
        self::skipWs($json, $pos, $len);
        if ($pos !== $len) {
            throw new JsonException('Trailing characters after JSON value.');
        }

        return $value;
    }

    private static function skipWs(string $json, int &$pos, int $len): void
    {
        while ($pos < $len && ($json[$pos] === ' ' || $json[$pos] === "\t" || $json[$pos] === "\r" || $json[$pos] === "\n")) {
            $pos++;
        }
    }

    private static function readValue(string $json, int &$pos, int $len, int $depth, bool $zeroFloat): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new JsonException('JSON nesting limit exceeded.');
        }
        if ($pos >= $len) {
            throw new JsonException('Unexpected end of JSON input.');
        }
        $ch = $json[$pos];

        return match ($ch) {
            '{' => self::readObject($json, $pos, $len, $depth + 1, $zeroFloat),
            '[' => self::readArray($json, $pos, $len, $depth + 1, $zeroFloat),
            '"' => self::readString($json, $pos, $len),
            't' => self::readLiteral($json, $pos, 'true', true),
            'f' => self::readLiteral($json, $pos, 'false', false),
            'n' => self::readLiteral($json, $pos, 'null', null),
            default => self::readNumber($json, $pos, $len, $zeroFloat),
        };
    }

    private static function readObject(string $json, int &$pos, int $len, int $depth, bool $zeroFloat): JsonObject
    {
        $pos++;
        $members = [];
        self::skipWs($json, $pos, $len);
        if ($pos < $len && $json[$pos] === '}') {
            $pos++;

            return new JsonObject([]);
        }
        while (true) {
            self::skipWs($json, $pos, $len);
            if ($pos >= $len || $json[$pos] !== '"') {
                throw new JsonException('Expected object key string.');
            }
            $key = self::readString($json, $pos, $len);
            if (str_starts_with($key, "\0")) {
                throw new JsonException('NUL-prefixed JSON object key forbidden.');
            }
            if (array_key_exists($key, $members)) {
                throw new DuplicateJsonKeyException(sprintf('Duplicate JSON object key "%s".', $key));
            }
            self::skipWs($json, $pos, $len);
            if ($pos >= $len || $json[$pos] !== ':') {
                throw new JsonException('Expected ":" after object key.');
            }
            $pos++;
            self::skipWs($json, $pos, $len);
            $members[$key] = self::readValue($json, $pos, $len, $depth, $zeroFloat);
            self::skipWs($json, $pos, $len);
            if ($pos >= $len) {
                throw new JsonException('Unterminated JSON object.');
            }
            if ($json[$pos] === '}') {
                $pos++;

                return new JsonObject($members);
            }
            if ($json[$pos] !== ',') {
                throw new JsonException('Expected "," or "}" in JSON object.');
            }
            $pos++;
        }
    }

    /** @return list<mixed> */
    private static function readArray(string $json, int &$pos, int $len, int $depth, bool $zeroFloat): array
    {
        $pos++;
        $items = [];
        self::skipWs($json, $pos, $len);
        if ($pos < $len && $json[$pos] === ']') {
            $pos++;

            return [];
        }
        while (true) {
            self::skipWs($json, $pos, $len);
            $items[] = self::readValue($json, $pos, $len, $depth, $zeroFloat);
            self::skipWs($json, $pos, $len);
            if ($pos >= $len) {
                throw new JsonException('Unterminated JSON array.');
            }
            if ($json[$pos] === ']') {
                $pos++;

                return $items;
            }
            if ($json[$pos] !== ',') {
                throw new JsonException('Expected "," or "]" in JSON array.');
            }
            $pos++;
        }
    }

    private static function readString(string $json, int &$pos, int $len): string
    {
        $start = $pos;
        $pos++;
        while ($pos < $len) {
            $ch = $json[$pos];
            if ($ch === '\\') {
                $pos += 2;

                continue;
            }
            if ($ch === '"') {
                $pos++;
                $raw = substr($json, $start, $pos - $start);
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                if (! is_string($decoded)) {
                    throw new JsonException('Malformed JSON string.');
                }

                return $decoded;
            }
            $pos++;
        }
        throw new JsonException('Unterminated JSON string.');
    }

    private static function readLiteral(string $json, int &$pos, string $literal, mixed $value): mixed
    {
        $l = strlen($literal);
        if (substr($json, $pos, $l) !== $literal) {
            throw new JsonException(sprintf('Invalid JSON literal near offset %d.', $pos));
        }
        $pos += $l;

        return $value;
    }

    private static function readNumber(string $json, int &$pos, int $len, bool $zeroFloat): int|float
    {
        if (preg_match('/\G-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/A', $json, $m, 0, $pos) !== 1) {
            throw new JsonException(sprintf('Invalid JSON number at offset %d.', $pos));
        }
        $raw = $m[0];
        $pos += strlen($raw);
        $isFloat = strpbrk($raw, '.eE') !== false;
        if ($zeroFloat && $isFloat) {
            throw new JsonException(sprintf('Floating-point JSON number "%s" forbidden when zeroFloat is enabled.', $raw));
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (! is_int($decoded) && ! is_float($decoded)) {
            throw new JsonException('Malformed JSON number.');
        }

        return $decoded;
    }
}
