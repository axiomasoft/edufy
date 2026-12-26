<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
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

    /** Postpone only the scheduling of one consumer's delivery; payload, owner revision and publication stay untouched. */
    public static function postponeDelivery(string $eventId, string $consumerKey, string $until): void
    {
        self::$administrator->table('integration.deliveries')->where('event_id', $eventId)
            ->where('consumer_key', $consumerKey)->update(['available_at' => $until]);
    }

    /** Postpone the deliveries of a named event type for one aggregate (e.g. a sibling revoke of the same sanction). */
    public static function postponeDeliveriesOf(string $eventName, string $aggregateId, string $consumerKey, string $until): void
    {
        self::$administrator->table('integration.deliveries')
            ->whereIn('event_id', fn ($query) => $query->select('event_id')->from('integration.publications')
                ->where('name', $eventName)->where('aggregate_id', $aggregateId))
            ->where('consumer_key', $consumerKey)->update(['available_at' => $until]);
    }

    /** Reset a transport catalog binding to an empty recipient list (the state a pinned catalog starts from). */
    public static function resetCatalogRecipients(string $producer, string $name, int $version): void
    {
        self::$administrator->statement("INSERT INTO integration.catalog (producer, name, version, recipients) VALUES (?, ?, ?, '{}') ON CONFLICT (producer, name, version) DO UPDATE SET recipients = '{}'", [$producer, $name, $version]);
    }

    /** Foreign-denial probe: a runtime LOGIN must not read another service's table. @return list<object> */
    public static function foreignRead(string $qualifiedTable): array
    {
        if (preg_match('/^[a-z_]+\.[a-z_]+$/D', $qualifiedTable) !== 1) {
            throw new RuntimeException('A qualified schema.table name is required.');
        }

        return DB::select('SELECT 1 FROM '.$qualifiedTable.' LIMIT 1');
    }

    /** Replay only the named completed deliveries while retaining their consumer inboxes. */
    public static function replayDeliveries(string $eventId, array $consumerKeys): int
    {
        return self::$administrator->table('integration.deliveries')->where('event_id', $eventId)
            ->whereIn('consumer_key', $consumerKeys)->where('state', 'completed')
            ->update(['state' => 'pending', 'available_at' => DB::raw('clock_timestamp()'), 'disposition' => null]);
    }

    /** Observe immutable transport catalog bindings without exposing an administrator connection to a module. */
    public static function catalogRecipients(string $producer, string $name, int $version): array
    {
        $row = self::$administrator->selectOne('SELECT array_to_json(recipients)::text AS recipients FROM integration.catalog WHERE producer = ? AND name = ? AND version = ?',
            [$producer, $name, $version]);
        if ($row === null) {
            throw new RuntimeException('The expected integration catalog binding is missing.');
        }

        return json_decode($row->recipients, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function resetTransport(string $producer): void
    {
        self::$administrator->delete('DELETE FROM integration.deliveries WHERE producer = ?', [$producer]);
        self::$administrator->delete('DELETE FROM integration.publications WHERE producer = ?', [$producer]);
    }

    /** Seed a minimal identity actor row via an admin connection for cross-service FK fixtures. */
    public static function seedIdentityUser(Connection|\PDO $connection, string $id, string $name, string $email, string $password = 'unused', bool $onConflictDoNothing = false): void
    {
        if ($connection instanceof \PDO) {
            $sql = 'INSERT INTO identity.users (id,name,email,password,created_at,updated_at) VALUES (?, ?, ?, ?, now(), now())'
                .($onConflictDoNothing ? ' ON CONFLICT (id) DO NOTHING' : '');
            $connection->prepare($sql)->execute([$id, $name, $email, $password]);

            return;
        }

        $row = ['id' => $id, 'name' => $name, 'email' => $email, 'password' => $password];
        if ($onConflictDoNothing) {
            $connection->table('identity.users')->insertOrIgnore($row);
        } else {
            $connection->table('identity.users')->insert($row);
        }
    }

    public static function restore(): void
    {
        if (self::$administrator !== null) {
            config()->set('database.connections.pgsql', self::$administrator->getConfig());
            DB::purge('pgsql');
            DB::purge('fixture_admin');
            self::$administrator = null;
            RefreshDatabaseState::$migrated = false;
        }
    }
}
