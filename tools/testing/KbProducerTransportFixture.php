<?php

declare(strict_types=1);

namespace Edufy\Tools\Testing;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Administrator observations and clock fixtures only; never creates publications, deliveries or recipient enrollments. */
final class KbProducerTransportFixture
{
    public static function freshLocalCatalog(): void
    {
        $admin = self::administrator();
        if ($admin->table('integration.publications')->where('producer', 'moderation')->exists()) {
            throw new RuntimeException('A fresh local catalog fixture requires an empty test transport.');
        }
        $admin->table('integration.catalog')->where('producer', 'moderation')->delete();
    }

    public static function publication(string $eventId): object
    {
        return self::administrator()->table('integration.publications')->where('producer', 'moderation')
            ->where('name', 'moderation.verdict.revoked')->where('event_id', $eventId)->sole();
    }

    public static function publicationExists(string $eventId): bool
    {
        return self::administrator()->table('integration.publications')->where('event_id', $eventId)->exists();
    }

    public static function defer(string $eventId): void
    {
        self::administrator()->table('integration.deliveries')->where('producer', 'moderation')
            ->where('event_id', $eventId)->where('consumer_key', 'content.kb_revision_withdrawal')->where('state', 'pending')
            ->update(['available_at' => now()->addHour()]);
    }

    public static function expireLease(string $eventId): void
    {
        self::administrator()->table('integration.deliveries')->where('producer', 'moderation')
            ->where('event_id', $eventId)->where('consumer_key', 'content.kb_revision_withdrawal')->where('state', 'leased')
            ->update(['lease_expires_at' => now()->subMinute()]);
    }

    private static function administrator(): Connection
    {
        $run = getenv('TEST_RUN_ID');
        $configuration = config('database.connections.fixture_admin');
        if (getenv('APP_ENV') !== 'testing' || ! is_string($run) || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $run) !== 1
            || ! is_array($configuration) || ($configuration['database'] ?? null) !== 'edufy_'.$run.'_test'
            || DB::connection()->getDatabaseName() !== $configuration['database']) {
            throw new RuntimeException('KB producer transport fixture requires its exact run-owned test database.');
        }
        $admin = DB::connection('fixture_admin');
        $marker = $admin->selectOne("SELECT shobj_description(oid, 'pg_database') AS marker FROM pg_database WHERE datname = current_database()")->marker;
        if ($marker !== 'edufy-test-run:'.$run) {
            throw new RuntimeException('KB producer transport fixture database marker mismatch.');
        }

        return $admin;
    }
}
