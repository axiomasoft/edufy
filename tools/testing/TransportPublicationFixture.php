<?php

declare(strict_types=1);

namespace Edufy\Tools\Testing;

use Edufy\Kernel\Events\EventEnvelopeData;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Test-only remote publication fixture. The sender LOGIN boundary has separate real-role DB proofs. */
final class TransportPublicationFixture
{
    public static function publish(EventEnvelopeData $event, string $producer, string $consumer): void
    {
        $run = getenv('TEST_RUN_ID');
        $configuration = config('database.connections.fixture_admin');
        if (getenv('APP_ENV') !== 'testing' || ! is_string($run) || $run === '' || ! is_array($configuration)
            || ($configuration['database'] ?? null) !== DB::connection()->getDatabaseName()
            || ! preg_match('/^[a-z][a-z0-9_]*[.][a-z][a-z0-9_.]*$/D', $consumer)) {
            throw new RuntimeException('Transport fixture requires the run-owned OwnerRuntimeFixture connection.');
        }
        $admin = DB::connection('fixture_admin');
        $marker = $admin->selectOne("SELECT shobj_description(oid, 'pg_database') AS marker FROM pg_database WHERE datname = current_database()")->marker;
        if ($marker !== 'edufy-test-run:'.$run) {
            throw new RuntimeException('Transport fixture database marker mismatch.');
        }
        $admin->transaction(function () use ($admin, $event, $producer, $consumer): void {
            $principal = $admin->selectOne('SELECT role_name FROM integration.principal_aliases WHERE alias = ?', [$producer]);
            $nameOwner = $admin->selectOne('SELECT role_name FROM integration.principal_aliases WHERE alias = ?', [explode('.', $event->name, 2)[0]]);
            if ($principal === null || $nameOwner === null || $principal->role_name !== $nameOwner->role_name) {
                throw new RuntimeException('Transport fixture sender/name owner mismatch.');
            }
            $admin->statement('INSERT INTO integration.catalog (producer, name, version, recipients) VALUES (?, ?, ?, ARRAY[?]::text[]) ON CONFLICT DO NOTHING',
                [$producer, $event->name, $event->schemaVersion, $consumer]);
            $admin->statement('INSERT INTO integration.publications (producer, event_id, name, version, recipients, payload,
                occurred_at, actor_type, actor_id, school_id, explicit_platform, publisher_role)
                VALUES (?, ?::uuid, ?, ?, ARRAY[?]::text[], ?::jsonb, ?::timestamptz, ?, ?::uuid, ?::uuid, ?, ?)
                ON CONFLICT (producer, event_id) DO NOTHING', [
                $producer, $event->eventId, $event->name, $event->schemaVersion, $consumer,
                json_encode($event->payload, JSON_THROW_ON_ERROR), $event->occurredAt->format('Y-m-d\TH:i:s.uP'),
                $event->actor['type'], $event->actor['id'], $event->schoolId, $event->schoolId === null, $principal->role_name,
            ]);
            $admin->statement('INSERT INTO integration.deliveries (event_id, consumer_key, producer) VALUES (?::uuid, ?, ?) ON CONFLICT DO NOTHING',
                [$event->eventId, $consumer, $producer]);
        });
    }
}
