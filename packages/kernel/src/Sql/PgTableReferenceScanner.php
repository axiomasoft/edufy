<?php

declare(strict_types=1);

namespace Edufy\Kernel\Sql;

/**
 * Extracts schema/table references from PostgreSQL SQL statements after comment/literal stripping.
 */
final class PgTableReferenceScanner
{
    /** @return list<SqlTableReference> */
    #[\NoDiscard]
    public static function scan(string $sql): array
    {
        $clean = SqlLexer::stripCommentsAndLiterals($sql);
        $refs = [];
        $pattern = '/\b(FROM|JOIN|INTO|UPDATE|DELETE\s+FROM|TRUNCATE(?:\s+TABLE)?|ALTER\s+TABLE(?:\s+IF\s+EXISTS)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?)\s+(?:ONLY\s+)?(?:"?([a-z_][a-z0-9_]*)"?\.)?"?([a-z_][a-z0-9_]*)"?/i';

        if (preg_match_all($pattern, $clean, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $m) {
                $op = strtoupper(preg_replace('/\s+/', ' ', trim($m[1])) ?? $m[1]);
                $schema = $m[2] !== '' ? strtolower($m[2]) : null;
                $table = strtolower($m[3]);
                if (in_array($table, ['select', 'lateral', 'unnest', 'values', 'only', 'set'], true)) {
                    continue;
                }
                $refs[] = new SqlTableReference($schema, $table, $op);
            }
        }

        return $refs;
    }
}
