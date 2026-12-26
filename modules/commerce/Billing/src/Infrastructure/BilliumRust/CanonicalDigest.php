<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Edufy\Kernel\Json\JcsCanonicalizer;
use stdClass;

/** RFC 8785 canonicalization and prefixed SHA-256 digests replacing legacy billium-contracts Codec. */
final class CanonicalDigest
{
    public static function canonicalize(mixed $value): string
    {
        $jcs = new JcsCanonicalizer;

        return is_string($value) ? $jcs->canonicalize($value) : $jcs->canonicalizeValue($value);
    }

    public static function digest(mixed $value, string $excludeMember = 'digest'): string
    {
        if (is_string($value)) {
            $value = json_decode($value, false, flags: JSON_THROW_ON_ERROR);
        }
        if ($value instanceof stdClass) {
            $value = clone $value;
            unset($value->{$excludeMember});
        } elseif (is_array($value) && ! array_is_list($value)) {
            unset($value[$excludeMember]);
        }

        return 'sha256:'.hash('sha256', self::canonicalize($value));
    }

    public static function json(mixed $value): string
    {
        return json_encode(self::ordered($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function ordered(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \DateTimeImmutable) {
            return $value->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        }
        if (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::ordered(...), $value);
    }
}
