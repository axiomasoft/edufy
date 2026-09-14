<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Settings;

use Illuminate\Database\Connection;
use LogicException;

/** School/region moves participate in the authoritative retention ancestry lease. */
final readonly class SettingsAncestrySqlGuard
{
    /** @param array<int,mixed> $bindings */
    public function check(string $sql, array $bindings, Connection $connection): void
    {
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql) ?? $sql;
        if (! preg_match('/\bupdate\s+(?:only\s+)?(?:"?[a-z_][a-z0-9_]*"?\.)?"?(org_schools|org_regions)"?\s+.*?\bset\s+(.*?)(?:\bwhere\b|$)/is', $sql, $target)
            || ! preg_match('/\b(country_id|region_id|network_id|type_id)\b/i', $target[2])) {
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
        $level = $target[1] === 'org_schools' ? 'school' : 'region';
        $connection->select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['settings-ancestry:'.$level.':'.$value]);
    }
}
