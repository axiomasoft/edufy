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

    /**
     * Classifies one SQL statement.
     *
     * `tables` is empty when the statement is a write whose target cannot be named.
     * Sequence and catalog-maintenance statements are `none`: they are not table writes.
     *
     * @return array{access: 'read'|'write'|'none', tables: list<string>}
     */
    public static function statementAccess(string $sql): array
    {
        $stripped = preg_replace('/\/\*.*?\*\//s', '', $sql) ?? $sql;
        $stripped = preg_replace('/--.*?(\R|$)/', ' ', $stripped) ?? $stripped;
        $stripped = preg_replace("/'(?:''|[^'])*'/", "''", $stripped) ?? $stripped;
        $stripped = preg_replace('/\bon\s+(update|delete)\b/i', ' ', $stripped) ?? $stripped;
        $stripped = preg_replace('/\bfor\s+update\b/i', ' ', $stripped) ?? $stripped;
        $stripped = trim($stripped);

        if (preg_match('/^(select|with|show|explain|values)\b/i', $stripped) === 1) {
            return ['access' => 'read', 'tables' => []];
        }

        if (preg_match('/^(create|drop|alter)\s+sequence\b/i', $stripped) === 1
            || preg_match('/^create\s+extension\b/i', $stripped) === 1
            || preg_match('/^create\s+(?:or\s+replace\s+)?function\b/i', $stripped) === 1
            || preg_match('/^drop\s+function\b/i', $stripped) === 1
            || preg_match('/^drop\s+index\b/i', $stripped) === 1) {
            return ['access' => 'none', 'tables' => []];
        }

        if (preg_match('/^(create|drop)\s+trigger\b/i', $stripped) === 1) {
            if (preg_match('/\bon\s+((?:"[^"]+"|[A-Za-z_][A-Za-z0-9_]*)(?:\s*\.\s*(?:"[^"]+"|[A-Za-z_][A-Za-z0-9_]*))?)/i', $stripped, $trigger) === 1) {
                return ['access' => 'write', 'tables' => [self::bareTable($trigger[1])]];
            }

            return ['access' => 'none', 'tables' => []];
        }

        if (preg_match('/\bmerge\s+into(?:\s+only)?\s+((?:"[^"]+"|[A-Za-z_][A-Za-z0-9_]*)(?:\s*\.\s*(?:"[^"]+"|[A-Za-z_][A-Za-z0-9_]*))?)/i', $stripped, $merge) === 1) {
            return ['access' => 'write', 'tables' => [self::bareTable($merge[1])]];
        }

        $stripped = preg_replace('/\bupdate\s+or\s+delete\b/i', ' ', $stripped) ?? $stripped;
        $stripped = preg_replace('/\bupdate\s+set\b/i', ' ', $stripped) ?? $stripped;

        if (preg_match('/^create\s+(?:unique\s+)?index\b/i', $stripped) === 1) {
            if (preg_match('/\bon\s+((?:"[^"]+"|[A-Za-z_][A-Za-z0-9_]*)(?:\s*\.\s*(?:"[^"]+"|[A-Za-z_][A-Za-z0-9_]*))?)/i', $stripped, $index) === 1) {
                return ['access' => 'write', 'tables' => [self::bareTable($index[1])]];
            }

            return ['access' => 'none', 'tables' => []];
        }

        $pattern = '/\b(?:insert\s+into|delete\s+from|alter\s+table|drop\s+table(?:\s+if\s+exists)?|create\s+table(?:\s+if\s+not\s+exists)?|truncate(?:\s+table)?|update)\s+((?:"[^"]+"|[A-Za-z_][A-Za-z0-9_]*)(?:\s*\.\s*(?:"[^"]+"|[A-Za-z_][A-Za-z0-9_]*))?)/i';

        if (preg_match_all($pattern, $stripped, $matches) < 1) {
            if (preg_match('/\b(insert|update|delete|alter|drop|truncate|create)\b/i', $stripped) === 1) {
                return ['access' => 'write', 'tables' => []];
            }

            return ['access' => 'none', 'tables' => []];
        }

        $tables = [];

        foreach ($matches[1] as $token) {
            $tables[] = self::bareTable($token);
        }

        return ['access' => 'write', 'tables' => array_values(array_unique($tables))];
    }

    private static function bareTable(string $token): string
    {
        $token = str_replace('"', '', $token);

        if (! str_contains($token, '.')) {
            return trim($token);
        }

        [$schema, $table] = array_map(trim(...), explode('.', $token, 2));

        if (in_array(strtolower($schema), self::SYSTEM_SCHEMAS, true)) {
            return strtolower($schema).'.'.$table;
        }

        return $table;
    }
}
