<?php

declare(strict_types=1);

namespace Edufy\Kernel\Json;

final class JcsDigest
{
    public const string PREFIX = 'jcs-sha256-v1:';

    #[\NoDiscard]
    public static function hashValue(mixed $value, bool $zeroFloat = false): string
    {
        $canonical = (new JcsCanonicalizer)->canonicalizeValue($value, $zeroFloat);

        return self::PREFIX.hash('sha256', $canonical);
    }

    #[\NoDiscard]
    public static function hashJson(string $json, bool $zeroFloat = false): string
    {
        $canonical = (new JcsCanonicalizer)->canonicalize($json, $zeroFloat);

        return self::PREFIX.hash('sha256', $canonical);
    }
}
