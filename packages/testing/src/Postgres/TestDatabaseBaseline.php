<?php

declare(strict_types=1);

namespace Edufy\Testing\Postgres;

use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use LogicException;
use PDO;
use Pdo\Pgsql;
use Throwable;

/**
 * Restores a freshly migrated multi-schema PostgreSQL test database without re-running migrations.
 *
 * Captures the catalog fingerprint, every non-empty table's COPY rows (parents before children),
 * content digests, and sequence positions across all non-system schemas. When the schema is unchanged,
 * TRUNCATE ... CASCADE + COPY + setval reproduces the exact migrated state in milliseconds.
 * Any DDL drift returns false so the caller cleanly falls back to migrate:fresh.
 *
 * All SQL runs directly through raw Pdo\Pgsql so Laravel's beforeExecuting tenant guard hook
 * does not reject baseline inspection/restoration outside an application tenant context.
 */
final class TestDatabaseBaseline
{
    private const string USER_SCHEMAS_SQL = "SELECT nspname FROM pg_namespace WHERE nspname NOT IN ('pg_catalog', 'information_schema') AND nspname NOT LIKE 'pg_toast%' AND nspname NOT LIKE 'pg_temp%' ORDER BY nspname";

    /** @var array<string, self> keyed by connection name and database */
    private static array $baselines = [];

    /**
     * @param  list<array{schema: string, name: string}>  $tables
     * @param  array<string, list<string>>  $seeded  keyed by "schema"."table"
     * @param  array<string, array{value: int, called: bool}>  $sequences  keyed by "schema"."seq"
     * @param  array<string, string>  $digests  keyed by "schema"."table"
     */
    private function __construct(
        private readonly string $fingerprint,
        private readonly array $tables,
        private readonly array $seeded,
        private readonly array $sequences,
        private readonly array $digests,
    ) {}

    public static function hasBaseline(Connection $connection): bool
    {
        return isset(self::$baselines[self::key($connection)]);
    }

    public static function forget(Connection $connection): void
    {
        unset(self::$baselines[self::key($connection)]);
    }

    public static function capture(Connection $connection): void
    {
        $pdo = self::pdo($connection);
        if ($pdo === null) {
            return;
        }

        $tables = self::tables($pdo);
        $nonEmpty = self::nonEmpty($pdo, $tables);
        $triggered = self::qualifiedList(self::fetchRows(
            $pdo,
            "SELECT DISTINCT n.nspname AS schema, c.relname AS name
            FROM pg_trigger t
            JOIN pg_class c ON c.oid = t.tgrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname NOT IN ('pg_catalog', 'information_schema')
              AND n.nspname NOT LIKE 'pg_toast%'
              AND n.nspname NOT LIKE 'pg_temp%'
              AND NOT t.tgisinternal
              AND (t.tgtype & 4) <> 0",
        ));
        $nonEmptyKeys = array_map(self::fqn(...), $nonEmpty);
        $triggeredKeys = array_map(self::fqn(...), $triggered);
        if (array_intersect($nonEmptyKeys, $triggeredKeys) !== []) {
            // COPY would fire INSERT triggers and diverge from the migrated rows.
            return;
        }

        $seeded = [];
        foreach (self::parentsFirst($pdo, $nonEmpty) as $table) {
            $fqn = self::fqn($table);
            $rows = $pdo->copyToArray($fqn);
            if ($rows === false) {
                throw new LogicException("Test database baseline could not capture {$fqn}.");
            }
            $seeded[$fqn] = array_values($rows);
        }

        self::$baselines[self::key($connection)] = new self(
            fingerprint: self::fingerprint($pdo),
            tables: $tables,
            seeded: $seeded,
            sequences: self::sequences($pdo),
            digests: self::digests($pdo, array_keys($seeded)),
        );
    }

    public static function isPristine(Connection $connection): bool
    {
        $baseline = self::$baselines[self::key($connection)] ?? null;
        $pdo = self::pdo($connection);
        if ($baseline === null || $pdo === null || self::fingerprint($pdo) !== $baseline->fingerprint) {
            return false;
        }

        $nonEmptyKeys = array_map(self::fqn(...), self::nonEmpty($pdo, $baseline->tables));
        $seededKeys = array_keys($baseline->seeded);

        return array_diff($nonEmptyKeys, $seededKeys) === []
            && self::digests($pdo, $seededKeys) === $baseline->digests;
    }

    public static function restore(Connection $connection): bool
    {
        $baseline = self::$baselines[self::key($connection)] ?? null;
        $pdo = self::pdo($connection);
        if ($baseline === null || $pdo === null) {
            return false;
        }
        if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
            throw new LogicException('Test database baseline is restored only outside transactions.');
        }
        if (self::fingerprint($pdo) !== $baseline->fingerprint) {
            unset(self::$baselines[self::key($connection)]);

            return false;
        }

        $nonEmptyKeys = array_map(self::fqn(...), self::nonEmpty($pdo, $baseline->tables));
        $dirty = array_values(array_unique([...$nonEmptyKeys, ...array_keys($baseline->seeded)]));

        self::runInTransaction($pdo, static function () use ($pdo, $baseline, $dirty): void {
            if ($dirty !== []) {
                if ($pdo->exec('TRUNCATE '.implode(', ', $dirty).' CASCADE') === false) {
                    throw new LogicException('Test database baseline could not truncate dirty tables.');
                }
            }
            foreach ($baseline->seeded as $fqn => $rows) {
                if (! $pdo->copyFromArray($fqn, $rows)) {
                    throw new LogicException("Test database baseline could not restore {$fqn}.");
                }
            }
            if ($baseline->sequences !== []) {
                $values = [];
                $bindings = [];
                foreach ($baseline->sequences as $fqn => $position) {
                    $values[] = '(?::regclass, ?::bigint, ?::boolean)';
                    array_push($bindings, $fqn, $position['value'], $position['called'] ? 'true' : 'false');
                }
                self::fetchRows(
                    $pdo,
                    'SELECT setval(seq, position_value, called) FROM (VALUES '
                    .implode(', ', $values).') AS positions(seq, position_value, called)',
                    $bindings,
                );
            }
        });

        return true;
    }

    /** @param callable(): void $callback */
    private static function runInTransaction(Pgsql $pdo, callable $callback): void
    {
        if (! $pdo->beginTransaction()) {
            throw new LogicException('Test database baseline could not start a transaction.');
        }
        try {
            $callback();
            if (! $pdo->commit()) {
                throw new LogicException('Test database baseline could not commit restoration.');
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param  list<string>  $fqns
     * @return array<string, string>
     */
    private static function digests(Pgsql $pdo, array $fqns): array
    {
        if ($fqns === []) {
            return [];
        }

        $queries = array_map(
            static fn (string $fqn): string => 'SELECT ?::text AS fqn, md5(coalesce(string_agg(t::text, \'\' ORDER BY t::text), \'\')) AS digest FROM '.$fqn.' t',
            $fqns,
        );
        $digests = [];
        foreach (self::fetchRows($pdo, implode(' UNION ALL ', $queries), $fqns) as $row) {
            $fqn = $row['fqn'] ?? null;
            $digest = $row['digest'] ?? null;
            if (! is_string($fqn) || ! is_string($digest)) {
                throw new LogicException('Invalid seed digest returned by PostgreSQL.');
            }
            $digests[$fqn] = $digest;
        }
        ksort($digests);

        return $digests;
    }

    private static function pdo(Connection $connection): ?Pgsql
    {
        $pdo = $connection instanceof PostgresConnection ? $connection->getPdo() : null;

        return $pdo instanceof Pgsql ? $pdo : null;
    }

    private static function key(Connection $connection): string
    {
        return $connection->getName().'/'.$connection->getDatabaseName();
    }

    /**
     * @param  list<int|string>  $bindings
     * @return list<array<string, mixed>>
     */
    private static function fetchRows(Pgsql $pdo, string $sql, array $bindings = []): array
    {
        if ($bindings === []) {
            $statement = $pdo->query($sql);
            if ($statement === false) {
                throw new LogicException('Test database baseline query failed.');
            }
        } else {
            $statement = $pdo->prepare($sql);
            if ($statement === false || ! $statement->execute($bindings)) {
                throw new LogicException('Test database baseline prepared query failed.');
            }
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /** @return list<array{schema: string, name: string}> */
    private static function tables(Pgsql $pdo): array
    {
        return self::qualifiedList(self::fetchRows(
            $pdo,
            "SELECT n.nspname AS schema, c.relname AS name
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname IN (".self::USER_SCHEMAS_SQL.")
              AND c.relkind = 'r'
            ORDER BY n.nspname, c.relname",
        ));
    }

    /**
     * @param  list<array{schema: string, name: string}>  $tables
     * @return list<array{schema: string, name: string}>
     */
    private static function nonEmpty(Pgsql $pdo, array $tables): array
    {
        if ($tables === []) {
            return [];
        }

        $withPages = self::qualifiedList(self::fetchRows(
            $pdo,
            "SELECT n.nspname AS schema, c.relname AS name
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname IN (".self::USER_SCHEMAS_SQL.")
              AND c.relkind = 'r'
              AND pg_relation_size(c.oid, 'main') > 0
            ORDER BY n.nspname, c.relname",
        ));
        $pageKeys = array_flip(array_map(self::fqn(...), $withPages));
        $candidates = array_values(array_filter(
            $tables,
            static fn (array $table): bool => isset($pageKeys[self::fqn($table)]),
        ));
        if ($candidates === []) {
            return [];
        }

        $probes = array_map(
            static fn (array $table): string => 'SELECT '.$pdo->quote($table['schema']).' AS schema, '.$pdo->quote($table['name']).' AS name WHERE EXISTS (SELECT 1 FROM '.self::fqn($table).')',
            $candidates,
        );

        return self::qualifiedList(self::fetchRows($pdo, implode(' UNION ALL ', $probes)));
    }

    /**
     * @param  list<array{schema: string, name: string}>  $tables
     * @return list<array{schema: string, name: string}>
     */
    private static function parentsFirst(Pgsql $pdo, array $tables): array
    {
        $byKey = [];
        foreach ($tables as $table) {
            $byKey[self::fqn($table)] = $table;
        }
        $parents = array_fill_keys(array_keys($byKey), []);
        foreach (self::fetchRows(
            $pdo,
            "SELECT cn.nspname AS child_schema, c.relname AS child_name,
                    pn.nspname AS parent_schema, p.relname AS parent_name
            FROM pg_constraint k
            JOIN pg_class c ON c.oid = k.conrelid
            JOIN pg_namespace cn ON cn.oid = c.relnamespace
            JOIN pg_class p ON p.oid = k.confrelid
            JOIN pg_namespace pn ON pn.oid = p.relnamespace
            WHERE k.contype = 'f'
              AND cn.nspname IN (".self::USER_SCHEMAS_SQL.")
              AND c.oid <> p.oid",
        ) as $edge) {
            $childSchema = $edge['child_schema'] ?? null;
            $childName = $edge['child_name'] ?? null;
            $parentSchema = $edge['parent_schema'] ?? null;
            $parentName = $edge['parent_name'] ?? null;
            if (! is_string($childSchema) || ! is_string($childName) || ! is_string($parentSchema) || ! is_string($parentName)) {
                throw new LogicException('Invalid foreign-key edge returned by PostgreSQL.');
            }
            $child = self::fqn(['schema' => $childSchema, 'name' => $childName]);
            $parent = self::fqn(['schema' => $parentSchema, 'name' => $parentName]);
            if (isset($parents[$child], $parents[$parent])) {
                $parents[$child][] = $parent;
            }
        }

        $ordered = [];
        $orderedKeys = [];
        while ($parents !== []) {
            $ready = array_keys(array_filter(
                $parents,
                static fn (array $needs): bool => array_diff($needs, $orderedKeys) === [],
            ));
            if ($ready === []) {
                throw new LogicException('Seeded test tables reference each other in a cycle: '.implode(', ', array_keys($parents)));
            }
            foreach ($ready as $fqn) {
                $orderedKeys[] = $fqn;
                $ordered[] = $byKey[$fqn];
                unset($parents[$fqn]);
            }
        }

        return $ordered;
    }

    /** @return array<string, array{value: int, called: bool}> */
    private static function sequences(Pgsql $pdo): array
    {
        $seqs = self::qualifiedList(self::fetchRows(
            $pdo,
            "SELECT n.nspname AS schema, c.relname AS name
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname IN (".self::USER_SCHEMAS_SQL.")
              AND c.relkind = 'S'
            ORDER BY n.nspname, c.relname",
        ));
        if ($seqs === []) {
            return [];
        }

        $fqns = array_map(self::fqn(...), $seqs);
        $queries = array_map(
            static fn (string $fqn): string => 'SELECT ?::text AS fqn, last_value, is_called FROM '.$fqn,
            $fqns,
        );
        $positions = [];
        foreach (self::fetchRows($pdo, implode(' UNION ALL ', $queries), $fqns) as $row) {
            $fqn = $row['fqn'] ?? null;
            $lastValue = $row['last_value'] ?? null;
            if (! is_string($fqn) || (! is_int($lastValue) && ! is_string($lastValue))) {
                throw new LogicException('Invalid sequence position returned by PostgreSQL.');
            }
            $isCalled = $row['is_called'] ?? false;
            $positions[$fqn] = [
                'value' => (int) $lastValue,
                'called' => is_bool($isCalled) ? $isCalled : filter_var($isCalled, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return $positions;
    }

    private static function fingerprint(Pgsql $pdo): string
    {
        $statement = $pdo->query(<<<'SQL'
            WITH schemas AS (
                SELECT oid, nspname FROM pg_namespace
                WHERE nspname NOT IN ('pg_catalog', 'information_schema')
                  AND nspname NOT LIKE 'pg_toast%'
                  AND nspname NOT LIKE 'pg_temp%'
            ),
            relations AS (
                SELECT c.oid, s.nspname, c.relname, c.relkind, c.relpersistence, c.relam, c.reloptions, c.relispartition, c.relpartbound
                FROM pg_class c JOIN schemas s ON s.oid = c.relnamespace
            )
            SELECT md5(concat_ws('|',
                (SELECT string_agg(s.nspname, ',' ORDER BY s.nspname) FROM schemas s),
                (SELECT string_agg(c::text, ',' ORDER BY c.oid) FROM relations c),
                (SELECT string_agg((a.attrelid, a.attnum, a.attname, a.atttypid, a.atttypmod, a.attnotnull,
                        a.attidentity, a.attgenerated, a.attcollation, d.adbin)::text, ',' ORDER BY a.attrelid, a.attnum)
                    FROM pg_attribute a JOIN relations c ON c.oid = a.attrelid
                    LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
                    WHERE a.attnum > 0 AND NOT a.attisdropped),
                (SELECT string_agg(k::text, ',' ORDER BY k.oid) FROM pg_constraint k JOIN schemas s ON s.oid = k.connamespace),
                (SELECT string_agg(i::text, ',' ORDER BY i.indexrelid) FROM pg_index i JOIN relations c ON c.oid = i.indrelid),
                (SELECT string_agg(t::text, ',' ORDER BY t.oid) FROM pg_trigger t JOIN relations c ON c.oid = t.tgrelid WHERE NOT t.tgisinternal),
                (SELECT string_agg(p::text, ',' ORDER BY p.oid) FROM pg_proc p JOIN schemas s ON s.oid = p.pronamespace),
                (SELECT string_agg(t::text, ',' ORDER BY t.oid) FROM pg_type t JOIN schemas s ON s.oid = t.typnamespace),
                (SELECT string_agg(e::text, ',' ORDER BY e.oid) FROM pg_enum e JOIN pg_type t ON t.oid = e.enumtypid JOIN schemas s ON s.oid = t.typnamespace),
                (SELECT string_agg(q::text, ',' ORDER BY q.seqrelid) FROM pg_sequence q JOIN relations c ON c.oid = q.seqrelid)
            ))
            SQL);
        if ($statement === false) {
            throw new LogicException('Test database baseline fingerprint query failed.');
        }
        $value = $statement->fetchColumn();
        if (! is_string($value)) {
            throw new LogicException('Invalid catalog fingerprint returned by PostgreSQL.');
        }

        return $value;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{schema: string, name: string}>
     */
    private static function qualifiedList(array $rows): array
    {
        $list = [];
        foreach ($rows as $row) {
            $schema = $row['schema'] ?? null;
            $name = $row['name'] ?? null;
            if (! is_string($schema) || ! is_string($name)) {
                throw new LogicException('Invalid qualified relation returned by PostgreSQL.');
            }
            $list[] = ['schema' => $schema, 'name' => $name];
        }

        return $list;
    }

    /** @param array{schema: string, name: string} $relation */
    private static function fqn(array $relation): string
    {
        return self::quote($relation['schema']).'.'.self::quote($relation['name']);
    }

    private static function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
