<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Test-only switch after local fixture DDL. Only the owning runtime credential is exposed by tools/bin/test. */
final class OwnerRuntimeFixture
{
    private static ?Connection $administrator = null;

    public static function connect(): void
    {
        $runtime = getenv('EDUFY_TEST_OWNER_RUNTIME');
        $password = getenv('EDUFY_TEST_OWNER_PASSWORD');
        $schema = config('database.connections.pgsql.search_path');
        if (getenv('APP_ENV') !== 'testing' || ! is_string($schema) || $runtime !== $schema.'_runtime'
            || ! is_string($password) || $password === '' || DB::connection()->transactionLevel() !== 0) {
            throw new RuntimeException('Run this boundary fixture through tools/bin/test, outside a transaction.');
        }
        config()->set('database.connections.fixture_admin', config('database.connections.pgsql'));
        self::$administrator = DB::connection('fixture_admin');
        // The fresh local tables were made by the test administrator. Grant each local relation exactly the CRUD
        // rights provision gives the runtime; no schema, DDL, foreign relation or migration-history grants.
        foreach (DB::select('SELECT tablename FROM pg_tables WHERE schemaname = ? AND tablename <> ?', [$schema, 'migrations']) as $row) {
            $table = '"'.str_replace('"', '""', $schema).'"."'.str_replace('"', '""', $row->tablename).'"';
            DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON '.$table.' TO "'.$runtime.'"');
        }
        foreach (DB::select('SELECT sequencename FROM pg_sequences WHERE schemaname = ?', [$schema]) as $row) {
            $sequence = '"'.str_replace('"', '""', $schema).'"."'.str_replace('"', '""', $row->sequencename).'"';
            DB::statement('GRANT USAGE, SELECT, UPDATE ON SEQUENCE '.$sequence.' TO "'.$runtime.'"');
        }
        config()->set('database.connections.pgsql.username', $runtime);
        config()->set('database.connections.pgsql.password', $password);
        DB::purge('pgsql');
        $login = DB::selectOne('SELECT session_user AS login')->login;
        if ($login !== $runtime) {
            throw new RuntimeException('Owner fixture must use an actual runtime LOGIN.');
        }
    }

    /** Inspect transport state through the runner administrator, never grant catalog SELECT to a runtime. */
    public static function deliveries(string $eventId): array
    {
        return self::$administrator->select('SELECT * FROM integration.deliveries WHERE event_id = ?::uuid ORDER BY consumer_key', [$eventId]);
    }

    public static function due(string $eventId): void
    {
        self::$administrator->update("UPDATE integration.deliveries SET available_at = clock_timestamp() - interval '1 second' WHERE event_id = ?::uuid AND state = 'pending'", [$eventId]);
    }

    public static function resetTransport(string $producer): void
    {
        self::$administrator->delete('DELETE FROM integration.deliveries WHERE producer = ?', [$producer]);
        self::$administrator->delete('DELETE FROM integration.publications WHERE producer = ?', [$producer]);
    }

    public static function restore(): void
    {
        if (self::$administrator !== null) {
            config()->set('database.connections.pgsql', self::$administrator->getConfig());
            DB::purge('pgsql');
            DB::purge('fixture_admin');
            self::$administrator = null;
        }
    }
}
