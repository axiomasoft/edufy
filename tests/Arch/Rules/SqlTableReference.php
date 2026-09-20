<?php

declare(strict_types=1);

namespace Tests\Arch\Rules;

final class SqlTableReference
{
    private const SYSTEM_SCHEMAS = [
        'pg_catalog',
        'information_schema',
        'pg_toast',
    ];

    /** @var list<string> */
    private const SYSTEM_RELATIONS = [
        'pg_class',
        'pg_namespace',
        'pg_attribute',
        'pg_index',
        'pg_constraint',
    ];

    public static function normalize(string $reference): string
    {
        $reference = trim($reference);

        if (preg_match('/^(.+?)\s+as\s+\S+$/i', $reference, $matches) === 1) {
            return trim($matches[1]);
        }

        return $reference;
    }

    public static function isSystemRelation(string $reference): bool
    {
        $normalized = self::normalize($reference);

        if (str_contains($normalized, '.')) {
            $schema = strtolower(explode('.', $normalized, 2)[0]);

            return in_array($schema, self::SYSTEM_SCHEMAS, true);
        }

        return in_array($normalized, self::SYSTEM_RELATIONS, true);
    }
}
