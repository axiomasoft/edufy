<?php

declare(strict_types=1);

namespace Edufy\Runtime\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * a long-running worker reuses its PostgreSQL session for many jobs. Before each job every already-open
 * pgsql connection outside a transaction is returned to the role's clean state: session-level settings
 * (`set_config(..., false)`, e.g. edufy.* markers, lock/statement timeouts) are reset to the role defaults, the
 * configured search_path is re-applied and leaked session advisory locks are released. A job therefore never
 * inherits tenant markers or locks of the previous one; tenant context itself is a scoped PHP binding
 * (TenantContext) that the queue worker forgets per job. Nothing here authenticates an actor: authorization is the
 * LOGIN role (tools/bin/db), never a session setting.
 */
final class ConnectionHygiene
{
    /** @return list<string> names of the connections that were reset */
    public static function resetAll(DatabaseManager $db): array
    {
        $reset = [];
        foreach ($db->getConnections() as $name => $connection) {
            if (self::reset($connection)) {
                $reset[] = (string) $name;
            }
        }

        return $reset;
    }

    public static function reset(Connection $connection): bool
    {
        if ($connection->getDriverName() !== 'pgsql' || ! $connection->getRawPdo() instanceof \PDO || $connection->transactionLevel() > 0) {
            return false;
        }
        // SET LOCAL ends at COMMIT/ROLLBACK. RESET ALL also clears leaked session-level edufy.tenant_type and edufy.tenant_id.
        $connection->unprepared('RESET ALL; SELECT pg_advisory_unlock_all()');
        // Re-apply what the connector configured at connect time (search_path, timezone).
        $searchPath = $connection->getConfig('search_path');
        $schemas = is_array($searchPath) ? $searchPath : (is_string($searchPath) ? explode(',', $searchPath) : []);
        $schemas = array_values(array_filter(array_map(static fn (mixed $s): string => trim((string) $s, " \t\"'"), $schemas), static fn (string $s): bool => $s !== ''));
        if ($schemas !== []) {
            $connection->unprepared('SET search_path TO '.implode(', ', array_map(static fn (string $s): string => '"'.str_replace('"', '""', $s).'"', $schemas)));
        }
        $timezone = $connection->getConfig('timezone');
        if (is_string($timezone) && $timezone !== '') {
            $connection->getPdo()->prepare('SELECT set_config(\'timezone\', ?, false)')->execute([$timezone]);
        }

        return true;
    }
}
