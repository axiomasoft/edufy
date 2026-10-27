<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Lifecycle;

use Carbon\CarbonImmutable;
use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Platform\Application\Erasure\SubmitErasureRequest;
use Platform\Application\Lifecycle\LifecycleCoordinator;
use Platform\Application\Lifecycle\RunRetentionPurge;
use Platform\Contracts\AccountRetentionClock;
use Platform\Contracts\LifecycleSchoolDirectory;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Erasure\ErasureStatus;
use Platform\Domain\Models\ErasureRequest;
use Platform\Domain\Models\LifecycleCommand;
use Platform\Infrastructure\Clients\Owners\HttpTenantPageReader;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

final class LifecycleCoordinationTest extends TestCase
{
    use CommittedDatabase;

    private const BEARER = 'platform-lifecycle-bearer-secret';

    protected function connectionsToTransact(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.wire.credentials', [[
            'caller' => 'school',
            'sha256' => hash('sha256', self::BEARER),
            'operations' => ['platform.lifecycle.submit', 'platform.lifecycle.status', 'platform.lifecycle.ack', 'platform.lifecycle_school_directory.school_ids'],
            'testing' => true,
        ]]);
        app()->forgetInstance(WireKernel::class);
        app()->forgetInstance(CredentialStore::class);
    }

    public function test_submit_ack_replay_and_conflict(): void
    {
        $subject = (string) Str::uuid();
        $operation = (string) Str::uuid();
        $body = $this->envelope(operation: $operation, purpose: 'lifecycle.submit', payload: ['request_type' => 'erasure', 'subject_id' => $subject]);
        $first = $this->withToken(self::BEARER)->postJson('/internal/v1/lifecycle/submit', $body);
        $again = $this->withToken(self::BEARER)->postJson('/internal/v1/lifecycle/submit', $body);
        $this->assertSame(202, $first->status());
        $this->assertSame($first->json('data.result.request_id'), $again->json('data.result.request_id'));
        $this->assertSame('true', $again->headers->get('Edufy-Idempotent-Replay'));
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $this->assertSame(1, ErasureRequest::query()->count());
        });
        $conflict = $body;
        $conflict['payload']['subject_id'] = (string) Str::uuid();
        $rejected = $this->withToken(self::BEARER)->postJson('/internal/v1/lifecycle/submit', $conflict);
        $this->assertSame(409, $rejected->status());
        $this->assertSame('idempotency_conflict', $rejected->json('code'));

        $requestId = (string) $first->json('data.result.request_id');
        $status = $this->withToken(self::BEARER)->postJson('/internal/v1/lifecycle/status', $this->envelope(operation: (string) Str::uuid(), purpose: 'lifecycle.status', payload: ['request_id' => $requestId]));
        $this->assertSame(200, $status->status());
        $identityCommand = null;
        foreach ($status->json('data.result.commands') as $command) {
            if ($command['owner'] === 'identity') {
                $identityCommand = $command['command_id'];
            }
        }
        $this->assertIsString($identityCommand);
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($requestId, $subject, $identityCommand): void {
            $ack = $this->envelope(operation: (string) Str::uuid(), purpose: 'lifecycle.ack', payload: [
                'owner' => 'identity',
                'command_id' => $identityCommand,
                'version' => 1,
                'disposition' => 'deleted',
                'deleted_at' => CarbonImmutable::now('UTC')->subYears(4)->toIso8601String(),
            ]);
            $stored = $this->withToken(self::BEARER)->postJson('/internal/v1/lifecycle/ack', $ack);
            $replay = $this->withToken(self::BEARER)->postJson('/internal/v1/lifecycle/ack', $ack);
            $this->assertSame(200, $stored->status());
            $this->assertSame('deleted', $replay->json('data.result.disposition'));
            $changed = $ack;
            $changed['payload']['disposition'] = 'retained';
            $this->assertSame(409, $this->withToken(self::BEARER)->postJson('/internal/v1/lifecycle/ack', $changed)->status());
            $school = LifecycleCommand::query()->where('request_id', $requestId)->where('owner', 'school')->firstOrFail();
            $directory = $this->envelope(operation: (string) Str::uuid(), purpose: 'lifecycle.ack', payload: [
                'owner' => 'school',
                'command_id' => $school->id,
                'version' => 1,
                'disposition' => 'retained',
                'school_ids' => [(string) Str::uuid()],
            ]);
            $this->assertSame(200, $this->withToken(self::BEARER)->postJson('/internal/v1/lifecycle/ack', $directory)->status());
            $deletedAt = app(AccountRetentionClock::class)->deletedAt(accountId: $subject);
            $this->assertInstanceOf(CarbonImmutable::class, $deletedAt);
            $this->assertNull(app(AccountRetentionClock::class)->deletedAt(accountId: (string) Str::uuid()));
        });
        $ids = iterator_to_array(app(LifecycleSchoolDirectory::class)->schoolIds());
        $this->assertCount(1, $ids);
    }

    public function test_missing_directory_and_empty_list_fail_closed(): void
    {
        DB::table('lifecycle_directory_entries')->update(['current' => false]);
        try {
            iterator_to_array(app(LifecycleSchoolDirectory::class)->schoolIds());
            $this->fail('missing acknowledgement succeeded');
        } catch (CapabilityUnavailable) {
            $this->assertTrue(true);
        }
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $request = app(SubmitErasureRequest::class)->execute(subjectUserId: (string) Str::uuid(), requestedBy: (string) Str::uuid());
            $school = LifecycleCommand::query()->where('request_id', $request->id)->where('owner', 'school')->firstOrFail();
            app(LifecycleCoordinator::class)->acknowledge(owner: 'school', commandId: $school->id, version: 1, disposition: 'retained', entryIds: []);
        });
        $this->expectException(CapabilityUnavailable::class);
        iterator_to_array(app(LifecycleSchoolDirectory::class)->schoolIds());
    }

    public function test_directory_validates_the_entire_current_acknowledgement_before_yielding(): void
    {
        $schoolId = (string) Str::uuid();
        $this->acknowledgeSchoolIds([$schoolId]);
        foreach ([[$schoolId, null], [$schoolId, ''], ['school' => $schoolId]] as $ids) {
            DB::table('lifecycle_directory_entries')->where('current', true)->update([
                'entry_ids' => json_encode($ids, JSON_THROW_ON_ERROR),
            ]);
            $seen = [];
            try {
                foreach (app(LifecycleSchoolDirectory::class)->schoolIds() as $id) {
                    $seen[] = $id;
                }
                $this->fail('A malformed acknowledgement supplied schools.');
            } catch (CapabilityUnavailable) {
                $this->assertSame([], $seen);
            }
        }
    }

    public function test_current_acknowledgement_and_owner_inventory_are_independent_sources(): void
    {
        $inventoryId = (string) Str::uuid();
        $a = (string) Str::uuid();
        $b = (string) Str::uuid();
        config(['platform.wire.credentials.0.caller' => 'ai',
            'platform.wire.credentials.0.operations' => ['platform.tenants.read'],
            'platform.wire.tenant_directory_machine_grants' => ['ai' => ['school']],
            'platform.wire.tenant_owners.school' => [
                'url' => 'http://tenant-owner.invalid', 'credential' => str_repeat('o', 32), 'testing' => true,
            ]]);
        $reply = static function (RequestInterface $request) use ($inventoryId): Response {
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

            return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null,
                'data' => ['result' => ['tenants' => [['id' => $inventoryId, 'is_active' => false]], 'next_after_id' => null]],
            ], JSON_THROW_ON_ERROR));
        };
        app()->instance(HttpTenantPageReader::class, new HttpTenantPageReader(app(ContractCatalog::class),
            new Client(['handler' => new MockHandler(array_fill(0, 3, $reply))])));
        $readInventory = function () use ($inventoryId): void {
            $this->withToken(self::BEARER)->postJson('/internal/v1/tenants/read', $this->envelope(
                operation: (string) Str::uuid(), purpose: 'tenants.read',
                payload: ['scope_type' => 'school', 'after_id' => null, 'limit' => 1000],
            ))->assertOk()->assertJsonPath('data.result', [
                'tenants' => [['id' => $inventoryId, 'state' => false]], 'next_after_id' => null,
            ]);
        };

        DB::table('lifecycle_directory_entries')->where('current', true)->update(['current' => false]);
        $readInventory();
        $this->assertDirectoryUnavailable();

        $this->acknowledgeSchoolIds([$inventoryId]);
        $this->acknowledgeSchoolIds([$b, $a, $b]);
        $readInventory();
        $this->assertSame([$b, $a, $b], iterator_to_array(app(LifecycleSchoolDirectory::class)->schoolIds()));

        $this->acknowledgeSchoolIds([]);
        $readInventory();
        $this->assertDirectoryUnavailable();
    }

    private function acknowledgeSchoolIds(array $ids): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($ids): void {
            $request = app(SubmitErasureRequest::class)->execute(subjectUserId: (string) Str::uuid(), requestedBy: (string) Str::uuid());
            $command = LifecycleCommand::query()->where('request_id', $request->id)->where('owner', 'school')->sole();
            app(LifecycleCoordinator::class)->acknowledge(owner: 'school', commandId: $command->id, version: 1, disposition: 'retained', entryIds: $ids);
        });
    }

    private function assertDirectoryUnavailable(): void
    {
        try {
            iterator_to_array(app(LifecycleSchoolDirectory::class)->schoolIds());
            $this->fail('Missing or empty acknowledgement supplied schools.');
        } catch (CapabilityUnavailable) {
            $this->assertTrue(true);
        }
    }

    public function test_scheduler_replica_without_the_lease_changes_nothing(): void
    {
        $request = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(SubmitErasureRequest::class)->execute(subjectUserId: (string) Str::uuid(), requestedBy: (string) Str::uuid()));
        config(['database.connections.lease_peer' => config('database.connections.pgsql')]);
        $peer = DB::connection('lease_peer');
        $peer->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', ['platform:scheduler:erasure-run']);
        try {
            $this->artisan('erasure:run', ['--limit' => 1])->assertFailed()->expectsOutputToContain('blocked');
        } finally {
            $peer->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', ['platform:scheduler:erasure-run']);
            DB::purge('lease_peer');
        }
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($request): void {
            $this->assertSame(ErasureStatus::Received, $request->refresh()->status);
        });
    }

    public function test_missing_carrier_fails_the_purge(): void
    {
        DB::statement('ALTER TABLE cache_locks RENAME TO cache_locks_hidden');
        try {
            app(RunRetentionPurge::class)->execute(contour: 'audit_log');
            $this->fail('missing carrier was treated as success');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('Missing registered carrier', $exception->getMessage());
        } finally {
            DB::statement('ALTER TABLE cache_locks_hidden RENAME TO cache_locks');
        }
    }

    public function test_runtime_is_refused_and_maintenance_purges_only_its_partition(): void
    {
        $this->seed(SetScopeLevelsSeeder::class);
        $this->seed(SetDefinitionsSeeder::class);
        DB::statement("CREATE TABLE audit_retention_old PARTITION OF audit_log FOR VALUES FROM ('2020-01-01') TO ('2020-02-01')");
        $this->ensurePlatformRoles();
        $this->switch('platform_runtime');
        try {
            app(RunRetentionPurge::class)->execute(contour: 'audit_log');
            $this->fail('runtime purge reported success');
        } catch (LogicException $exception) {
            $message = $exception->getPrevious()?->getMessage() ?? $exception->getMessage();
            $this->assertStringContainsString('platform_runtime is refused before DDL', $message);
        } finally {
            $this->switch(null);
        }
        $this->assertNotNull(DB::selectOne("SELECT to_regclass('audit_retention_old') AS relation")->relation);
        $this->switch('platform_maintenance');
        try {
            $result = app(RunRetentionPurge::class)->execute(contour: 'audit_log');
        } finally {
            $this->switch(null);
        }
        $this->assertSame(1, $result['audit_log']['purged']);
        $this->assertNull(DB::selectOne("SELECT to_regclass('audit_retention_old') AS relation")->relation);
    }

    /** @param array<string, mixed> $payload */
    private function envelope(string $operation, string $purpose, array $payload): array
    {
        return [
            'operation_id' => $operation,
            'correlation_id' => (string) Str::uuid(),
            'causation_id' => null,
            'actor_credential' => null,
            'scope' => ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose],
            'reason' => null,
            'payload' => $payload,
            'expected_revision' => null,
        ];
    }

    private static function rolePassword(): string
    {
        $provisioned = getenv('EDUFY_TEST_OWNER_PASSWORD');

        return is_string($provisioned) && $provisioned !== '' ? $provisioned : 'lifecycle-test-secret';
    }

    private function ensurePlatformRoles(): void
    {
        DB::unprepared(<<<'SQL'
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_owner') THEN CREATE ROLE platform_owner NOLOGIN; END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_maintenance') THEN CREATE ROLE platform_maintenance LOGIN PASSWORD 'lifecycle-test-secret'; END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_runtime') THEN CREATE ROLE platform_runtime LOGIN PASSWORD 'lifecycle-test-secret'; END IF;
END $$;
SQL);
        // Keep the provisioned runtime secret: rotating a shared LOGIN role breaks every later test of the run (cf. 990b6917).
        $secret = DB::getPdo()->quote(self::rolePassword());
        DB::unprepared("ALTER ROLE platform_runtime PASSWORD {$secret}");
        DB::unprepared("ALTER ROLE platform_maintenance PASSWORD {$secret}");
        $database = (string) config('database.connections.pgsql.database');
        DB::unprepared('GRANT CONNECT ON DATABASE "'.$database.'" TO platform_maintenance, platform_runtime');
        DB::unprepared('GRANT platform_owner TO platform_maintenance WITH INHERIT FALSE, SET TRUE');
        DB::unprepared('ALTER ROLE platform_maintenance SET role TO platform_owner');
        DB::unprepared('ALTER ROLE platform_maintenance SET search_path TO platform');
        DB::unprepared('ALTER ROLE platform_runtime SET search_path TO platform');
        DB::unprepared('GRANT USAGE ON SCHEMA platform TO platform_owner, platform_runtime');
        DB::unprepared('GRANT SELECT ON ALL TABLES IN SCHEMA platform TO platform_runtime');
        DB::unprepared('GRANT ALL ON ALL TABLES IN SCHEMA platform TO platform_owner');
        DB::unprepared('GRANT ALL ON ALL SEQUENCES IN SCHEMA platform TO platform_owner');
        DB::statement('ALTER TABLE audit_log OWNER TO platform_owner');
        foreach (DB::select("SELECT c.relname FROM pg_class c JOIN pg_inherits i ON i.inhrelid = c.oid WHERE i.inhparent = 'audit_log'::regclass") as $row) {
            DB::statement('ALTER TABLE "'.$row->relname.'" OWNER TO platform_owner');
        }
        DB::statement('ALTER TABLE retention_partition_steps OWNER TO platform_owner');
    }

    private function switch(?string $role): void
    {
        $connection = config('database.connections.pgsql');
        $username = $role ?? (string) env('DB_USERNAME', $connection['username']);
        $password = $role === null ? (string) env('DB_PASSWORD', $connection['password']) : self::rolePassword();
        if ($role === null && ! isset($this->originalUser)) {
            return;
        }
        if (! isset($this->originalUser)) {
            $this->originalUser = (string) $connection['username'];
            $this->originalPassword = (string) $connection['password'];
        }
        if ($role === null) {
            $username = $this->originalUser;
            $password = $this->originalPassword;
        }
        config([
            'database.connections.pgsql.username' => $username,
            'database.connections.pgsql.password' => $password,
        ]);
        DB::purge('pgsql');
        DB::reconnect('pgsql');
    }

    private string $originalUser;

    private string $originalPassword;
}
