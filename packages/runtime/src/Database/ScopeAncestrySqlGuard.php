<?php

declare(strict_types=1);

namespace Edufy\Runtime\Database;

use Edufy\Kernel\Settings\ScopeAncestryLeases;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Generic part of the former Platform SettingsAncestrySqlGuard: an UPDATE of a registered ancestry column takes the
 * exclusive ancestry lease of exactly one row inside a transaction. Tables and columns come from the owners
 * (ScopeAncestryLeases); this class names none.
 */
final readonly class ScopeAncestrySqlGuard
{
    public function __construct(private ScopeAncestryLeases $leases) {}

    /** @param array<int, mixed> $bindings */
    public function check(string $sql, array $bindings, Connection $connection): void
    {
        $tables = $this->leases->tables();
        if ($tables === []) {
            return;
        }
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql) ?? $sql;
        $names = implode('|', array_map(static fn (string $t): string => preg_quote($t, '/'), array_keys($tables)));
        if (! preg_match('/\bupdate\s+(?:only\s+)?(?:"?[a-z_][a-z0-9_]*"?\.)?"?('.$names.')"?\s+.*?\bset\s+(.*?)(?:\bwhere\b|$)/is', $sql, $target)) {
            return;
        }
        $lease = $tables[strtolower($target[1])] ?? null;
        $columns = implode('|', array_map(static fn (string $c): string => preg_quote($c, '/'), $lease['columns'] ?? []));
        if ($lease === null || ! preg_match('/\b('.$columns.')\b/i', $target[2])) {
            return;
        }
        // Qualified, aliased, bulk, CTE and indirect predicates cannot identify one ancestry lease.
        $table = preg_quote($target[1], '/');
        if ($connection->transactionLevel() === 0 || ! preg_match('/^\s*update\s+"?'.$table.'"?\s+set\s+(.*?)\s+where\s+(?:"?'.$table.'"?\.)?"?id"?\s*=\s*\?\s*;?\s*$/is', $sql, $single)) {
            throw new LogicException('Scope ancestry changes require a transaction and one explicit primary-key ID.');
        }
        $value = $bindings[substr_count($single[1], '?')] ?? null;
        if (! is_string($value) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value)) {
            throw new LogicException('Scope ancestry requires one UUID.');
        }
        $connection->select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: [ScopeAncestryLeases::LOCK_PREFIX.':'.$lease['level'].':'.$value]);
    }
}
