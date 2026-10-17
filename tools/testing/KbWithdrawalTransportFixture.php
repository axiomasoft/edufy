<?php

declare(strict_types=1);

namespace Edufy\Tools\Testing;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Named test-only provenance negatives, not an alternate producer or delivery engine. */
final class KbWithdrawalTransportFixture
{
    public static function invalidateOrigin(string $eventId, string $field, mixed $value): void
    {
        $run = getenv('TEST_RUN_ID');
        $configuration = config('database.connections.fixture_admin');
        if (getenv('APP_ENV') !== 'testing' || ! is_string($run) || $run === '' || ! is_array($configuration)
            || ($configuration['database'] ?? null) !== DB::connection()->getDatabaseName()
            || ! in_array($field, ['publisher_role', 'explicit_platform'], true)) {
            throw new RuntimeException('KB provenance fixture requires the run-owned OwnerRuntimeFixture administrator.');
        }
        $admin = DB::connection('fixture_admin');
        $marker = $admin->selectOne("SELECT shobj_description(oid, 'pg_database') AS marker FROM pg_database WHERE datname = current_database()")->marker;
        if ($marker !== 'edufy-test-run:'.$run) {
            throw new RuntimeException('KB provenance fixture database marker mismatch.');
        }
        if ($admin->table('integration.publications')->where('producer', 'moderation')
            ->where('event_id', $eventId)->where('name', 'moderation.verdict.revoked')->update([$field => $value]) !== 1) {
            throw new RuntimeException('KB provenance fixture requires one matching remote publication fixture.');
        }
    }
}
