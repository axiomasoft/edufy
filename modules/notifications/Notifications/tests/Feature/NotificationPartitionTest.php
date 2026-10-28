<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use LogicException;
use Notifications\Domain\Models\NotificationPartitionStep;
use Notifications\Infrastructure\Lifecycle\NotificationPartitionMaintenance;
use PDO;
use Tests\TestCase;

final class NotificationPartitionTest extends TestCase
{
    use DatabaseMigrations;

    private const PASSWORD = 'partition-test-secret';

    /** The provisioned owner/runtime test secret when present: rotating a shared login role's password here broke later tests on the same run (notifications_runtime). */
    private static function password(): string
    {
        $provisioned = getenv('EDUFY_TEST_OWNER_PASSWORD');

        return is_string($provisioned) && $provisioned !== '' ? $provisioned : self::PASSWORD;
    }

    /** @var array{username: string, password: string} */
    private array $admin;

    protected function connectionsToTransact(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $connection = config('database.connections.pgsql');
        $this->admin = ['username' => (string) $connection['username'], 'password' => (string) $connection['password']];
        $this->ensureRoles();
    }

    public function test_runtime_is_refused_before_ddl(): void
    {
        $this->partition('notifications_retention_guard', '2020-01-01', '2020-02-01');
        $this->switch('notifications_runtime');
        try {
            $this->purge(CarbonImmutable::now('UTC'));
            $this->fail('runtime reached DDL');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('notifications_runtime is refused before DDL', $exception->getMessage());
        } finally {
            $this->switch(null);
        }
        $this->assertNotNull(DB::selectOne("SELECT to_regclass('notifications_retention_guard') AS relation")->relation);
    }

    public function test_detach_drops_the_old_partition_and_keeps_the_neighbor_and_default(): void
    {
        $this->partition('notifications_retention_old', '2020-01-01', '2020-02-01');
        $this->partition('notifications_retention_neighbor', '2026-01-01', '2026-02-01');
        DB::statement('CREATE TABLE notifications_retention_default PARTITION OF notifications DEFAULT');
        $this->grantMaintenance();
        $this->switch('notifications_maintenance');
        try {
            DB::statement("SET lock_timeout = '1700ms'");
            $result = $this->purge(CarbonImmutable::now('UTC'));
            $this->assertSame('1700ms', DB::selectOne('SHOW lock_timeout')->lock_timeout);
        } finally {
            $this->switch(null);
        }
        $this->assertSame(1, $result->purged);
        $this->assertNull(DB::selectOne("SELECT to_regclass('notifications_retention_old') AS relation")->relation);
        $this->assertNotNull(DB::selectOne("SELECT to_regclass('notifications_retention_neighbor') AS relation")->relation);
        $this->assertNotNull(DB::selectOne("SELECT to_regclass('notifications_retention_default') AS relation")->relation);
        $this->assertSame('dropped', NotificationPartitionStep::query()->where('partition_name', 'notifications_retention_old')->value('status'));
    }

    public function test_tightened_policy_reattaches_a_detached_partition(): void
    {
        $this->partition('notifications_retention_recovery', '2024-01-01', '2024-02-01');
        $oid = DB::selectOne("SELECT to_regclass('notifications_retention_recovery')::oid AS oid")->oid;
        NotificationPartitionStep::query()->create([
            'parent_table' => 'notifications',
            'partition_name' => 'notifications_retention_recovery',
            'relation_oid' => (int) $oid,
            'lower_bound' => '2024-01-01',
            'upper_bound' => '2024-02-01',
            'status' => 'detaching',
        ]);
        DB::statement('ALTER TABLE notifications DETACH PARTITION notifications_retention_recovery CONCURRENTLY');
        DB::table('carrier_policy_override')->insert([
            'scope_type' => 'platform',
            'scope_id' => null,
            'setting_key' => 'ntf.retention_days',
            'value' => json_encode(3000, JSON_THROW_ON_ERROR),
            'updated_at' => now(),
        ]);
        $this->grantMaintenance();
        $this->switch('notifications_maintenance');
        try {
            $result = $this->purge(CarbonImmutable::now('UTC'));
        } finally {
            $this->switch(null);
        }
        $this->assertSame(0, $result->purged);
        $this->assertSame('attached', NotificationPartitionStep::query()->where('partition_name', 'notifications_retention_recovery')->value('status'));
        $this->assertTrue((bool) DB::selectOne("SELECT EXISTS(SELECT 1 FROM pg_inherits WHERE inhparent = 'notifications'::regclass AND inhrelid = 'notifications_retention_recovery'::regclass) AS attached")->attached);
    }

    public function test_finalize_completes_a_real_pending_detach(): void
    {
        $this->partition('notifications_retention_pending', '2020-01-01', '2020-02-01');
        $oid = DB::selectOne("SELECT to_regclass('notifications_retention_pending')::oid AS oid")->oid;
        NotificationPartitionStep::query()->create([
            'parent_table' => 'notifications',
            'partition_name' => 'notifications_retention_pending',
            'relation_oid' => (int) $oid,
            'lower_bound' => '2020-01-01',
            'upper_bound' => '2020-02-01',
            // Maintenance persists this state before issuing DETACH CONCURRENTLY.
            'status' => 'detaching',
        ]);
        $this->grantMaintenance();
        $blocker = $this->pdo($this->admin['username'], $this->admin['password']);
        $blocker->beginTransaction();
        $blocker->query('SELECT 1 FROM notifications_retention_pending');
        $worker = $this->worker();
        try {
            $pending = false;
            $deadline = microtime(true) + 8;
            do {
                $row = DB::selectOne("SELECT inhdetachpending FROM pg_inherits WHERE inhrelid = 'notifications_retention_pending'::regclass");
                $pending = (bool) ($row->inhdetachpending ?? false);
                if ($pending) {
                    break;
                }
                usleep(50_000);
            } while (microtime(true) < $deadline);
            $this->assertTrue($pending);
            proc_terminate($worker);
        } finally {
            if ($blocker->inTransaction()) {
                $blocker->commit();
            }
        }
        $this->switch('notifications_maintenance');
        try {
            $result = $this->purge(CarbonImmutable::now('UTC'));
        } finally {
            $this->switch(null);
        }
        $this->assertGreaterThanOrEqual(1, $result->purged);
        $this->assertNull(DB::selectOne("SELECT to_regclass('notifications_retention_pending') AS relation")->relation);
    }

    public function test_school_context_is_refused_before_capturing_partitions(): void
    {
        $this->partition('notifications_retention_school', '2020-01-01', '2020-02-01');
        $this->grantMaintenance();
        $this->switch('notifications_maintenance');
        try {
            app(TenantContext::class)->runFor(new TenantKey('school', '01920000-0000-7000-8000-0000000000b1'), function (): void {
                $this->expectException(LogicException::class);
                $this->expectExceptionMessage('Partition retention requires platform context.');
                app(NotificationPartitionMaintenance::class)->purge(CarbonImmutable::parse('2026-10-27T00:00:00Z'));
            });
        } finally {
            $this->switch(null);
            $this->assertSame(0, NotificationPartitionStep::query()->count());
            $this->assertNotNull(DB::selectOne("SELECT to_regclass('notifications_retention_school') AS relation")->relation);
        }
    }

    public function test_missing_tenant_context_is_refused_before_capturing_partitions(): void
    {
        $this->grantMaintenance();
        $this->switch('notifications_maintenance');
        app(TenantContext::class)->clear();
        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('Partition retention requires platform context.');
            app(NotificationPartitionMaintenance::class)->purge(CarbonImmutable::parse('2026-10-27T00:00:00Z'));
        } finally {
            $this->switch(null);
            $this->assertSame(0, NotificationPartitionStep::query()->count());
        }
    }

    public function test_wrong_schema_is_refused_before_capturing_partitions(): void
    {
        DB::statement('CREATE SCHEMA retention_other');
        DB::statement('GRANT USAGE ON SCHEMA retention_other TO notifications_owner');
        $this->grantMaintenance();
        $this->switch('notifications_maintenance');
        try {
            DB::statement('SET search_path TO retention_other, notifications');
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('Partition retention requires the notifications schema.');
            $this->purge();
        } finally {
            $this->switch(null);
            $this->assertSame(0, NotificationPartitionStep::query()->count());
            DB::statement('DROP SCHEMA retention_other');
        }
    }

    public function test_foreign_parent_journal_entries_are_not_processed(): void
    {
        DB::statement('CREATE TABLE notifications_retention_unrelated (id integer)');
        $step = $this->journal('notifications_retention_unrelated', 'detached');
        $step->update(['parent_table' => 'another_parent']);
        $this->grantMaintenance();
        $this->switch('notifications_maintenance');
        try {
            $result = $this->purge();
        } finally {
            $this->switch(null);
        }
        $this->assertSame(0, $result->purged);
        $this->assertNotNull(DB::selectOne("SELECT to_regclass('notifications_retention_unrelated') AS relation")->relation);
        $this->assertSame('detached', $step->refresh()->status);
    }

    public function test_replacement_oid_is_refused_before_recovery(): void
    {
        $name = 'notifications_retention_replaced';
        $this->partition($name, '2020-01-01', '2020-02-01');
        $step = $this->journal($name, 'detaching');
        DB::statement('ALTER TABLE notifications DETACH PARTITION "'.$name.'" CONCURRENTLY');
        DB::statement('DROP TABLE "'.$name.'"');
        DB::statement('CREATE TABLE "'.$name.'" (id integer)');
        $this->assertIdentityRefused($name, 'Unsafe notification partition identity');
        $this->assertSame('detaching', $step->refresh()->status);
    }

    public function test_replacement_oid_is_rechecked_under_the_drop_lock(): void
    {
        $name = 'notifications_retention_drop_race';
        $this->partition($name, '2020-01-01', '2020-02-01');
        $step = $this->journal($name, 'attached');
        $admin = $this->pdo($this->admin['username'], $this->admin['password']);
        $replaced = false;
        DB::listen(function (QueryExecuted $event) use ($admin, $name, &$replaced): void {
            if (! $replaced && $event->sql === 'ALTER TABLE notifications DETACH PARTITION "'.$name.'" CONCURRENTLY') {
                $replaced = true;
                $admin->exec('DROP TABLE "'.$name.'"');
                $admin->exec('CREATE TABLE "'.$name.'" (id integer)');
                $admin->exec('ALTER TABLE "'.$name.'" OWNER TO notifications_owner');
            }
        });
        $this->assertIdentityRefused($name, 'Unsafe notification partition identity');
        $this->assertTrue($replaced);
        $this->assertSame('detaching', $step->refresh()->status);
    }

    public function test_mismatched_journal_bounds_cannot_expire_a_recent_partition(): void
    {
        $name = 'notifications_retention_wrong_bounds';
        $this->partition($name, '2026-01-01', '2026-02-01');
        $step = $this->journal($name, 'attached');
        $this->assertIdentityRefused($name, 'Notification partition bounds differ from the recovery journal.');
        $this->assertSame('attached', $step->refresh()->status);
    }

    public function test_nested_partition_is_refused_instead_of_recursively_dropped(): void
    {
        $name = 'notifications_retention_nested';
        DB::statement("CREATE TABLE {$name} PARTITION OF notifications FOR VALUES FROM ('2020-01-01') TO ('2020-02-01') PARTITION BY RANGE (created_at)");
        $this->assertIdentityRefused($name, 'Unsafe notification partition identity');
    }

    public function test_recovery_journal_cannot_drop_another_parents_child(): void
    {
        $name = 'notifications_retention_foreign_child';
        DB::statement('CREATE TABLE notifications_retention_foreign_parent (created_at timestamptz) PARTITION BY RANGE (created_at)');
        DB::statement("CREATE TABLE {$name} PARTITION OF notifications_retention_foreign_parent FOR VALUES FROM ('2020-01-01') TO ('2020-02-01')");
        $step = $this->journal($name, 'detaching');
        $this->assertIdentityRefused($name, 'Notification partition belongs to another parent.');
        $this->assertSame('detaching', $step->refresh()->status);
    }

    public function test_missing_attachment_is_not_treated_as_recovery_without_a_detach_journal(): void
    {
        $name = 'notifications_retention_lost_parent';
        $this->partition($name, '2020-01-01', '2020-02-01');
        $this->journal($name, 'attached');
        DB::statement('ALTER TABLE notifications DETACH PARTITION "'.$name.'" CONCURRENTLY');
        $this->assertIdentityRefused($name, 'An attached notification partition lost its parent.');
    }

    public function test_busy_partition_is_skipped_without_detach(): void
    {
        $name = 'notifications_retention_busy';
        $this->partition($name, '2020-01-01', '2020-02-01');
        $blocker = $this->pdo($this->admin['username'], $this->admin['password']);
        $key = 'partition-retention:notifications:'.$name;
        $lock = $blocker->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))');
        $lock->execute([$key]);
        $this->grantMaintenance();
        $this->switch('notifications_maintenance');
        try {
            $result = $this->purge();
        } finally {
            $this->switch(null);
            $unlock = $blocker->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))');
            $unlock->execute([$key]);
        }
        $this->assertSame(0, $result->purged);
        $this->assertSame(['busy' => 1], $result->skipped);
        $this->assertSame('attached', NotificationPartitionStep::query()->where('partition_name', $name)->value('status'));
        $this->assertNotNull(DB::selectOne('SELECT to_regclass(?) AS relation', [$name])->relation);
    }

    public function test_lock_timeout_preserves_the_partition_and_restores_session_settings(): void
    {
        $name = 'notifications_retention_locked';
        $this->partition($name, '2020-01-01', '2020-02-01');
        DB::statement('CREATE TABLE notifications_retention_default PARTITION OF notifications DEFAULT');
        $this->grantMaintenance();
        $blocker = $this->pdo($this->admin['username'], $this->admin['password']);
        $blocker->beginTransaction();
        $blocker->exec('LOCK TABLE "'.$name.'" IN ACCESS EXCLUSIVE MODE');
        $this->switch('notifications_maintenance');
        try {
            DB::statement("SET lock_timeout = '1700ms'");
            try {
                $this->purge();
                $this->fail('A locked partition reached DROP.');
            } catch (QueryException $error) {
                $this->assertSame('55P03', $error->errorInfo[0]);
            }
            $this->assertSame('1700ms', DB::selectOne('SHOW lock_timeout')->lock_timeout);
            $key = 'partition-retention:notifications:'.$name;
            $lock = $blocker->prepare('SELECT pg_try_advisory_lock(hashtextextended(?, 0))');
            $lock->execute([$key]);
            $this->assertTrue($lock->fetchColumn());
            $unlock = $blocker->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))');
            $unlock->execute([$key]);
        } finally {
            $blocker->rollBack();
            $this->switch(null);
        }
        $this->assertNotNull(DB::selectOne('SELECT to_regclass(?) AS relation', [$name])->relation);
        $this->assertTrue((bool) DB::selectOne('SELECT EXISTS(SELECT 1 FROM pg_inherits WHERE inhparent = \'notifications\'::regclass AND inhrelid = to_regclass(?)) AS attached', [$name])->attached);
    }

    private function journal(string $name, string $status): NotificationPartitionStep
    {
        $oid = DB::selectOne('SELECT to_regclass(?)::oid AS oid', [$name])->oid;

        return NotificationPartitionStep::query()->create([
            'parent_table' => 'notifications', 'partition_name' => $name, 'relation_oid' => (int) $oid,
            'lower_bound' => '2020-01-01', 'upper_bound' => '2020-02-01', 'status' => $status,
        ]);
    }

    private function assertIdentityRefused(string $name, string $message): void
    {
        $this->grantMaintenance();
        $this->switch('notifications_maintenance');
        try {
            $this->purge();
            $this->fail('An unsafe journal entry reached DROP.');
        } catch (LogicException $error) {
            $this->assertStringContainsString($message, $error->getMessage());
        } finally {
            $this->switch(null);
        }
        $this->assertNotNull(DB::selectOne('SELECT to_regclass(?) AS relation', [$name])->relation);
    }

    private function purge(?CarbonImmutable $at = null): RetentionResult
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), fn (): RetentionResult => app(NotificationPartitionMaintenance::class)->purge($at ?? CarbonImmutable::parse('2026-10-27T00:00:00Z')));
    }

    private function partition(string $name, string $start, string $end): void
    {
        DB::statement("CREATE TABLE {$name} PARTITION OF notifications FOR VALUES FROM ('{$start}') TO ('{$end}')");
    }

    private function ensureRoles(): void
    {
        DB::unprepared(<<<'SQL'
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'notifications_owner') THEN
        CREATE ROLE notifications_owner NOLOGIN;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'notifications_maintenance') THEN
        CREATE ROLE notifications_maintenance LOGIN PASSWORD 'partition-test-secret';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'notifications_runtime') THEN
        CREATE ROLE notifications_runtime LOGIN PASSWORD 'partition-test-secret';
    END IF;
END $$;
SQL);
        $secret = DB::getPdo()->quote(self::password());
        DB::unprepared("ALTER ROLE notifications_runtime PASSWORD {$secret}");
        DB::unprepared("ALTER ROLE notifications_maintenance PASSWORD {$secret}");
        $database = (string) config('database.connections.pgsql.database');
        DB::unprepared('GRANT CONNECT ON DATABASE "'.$database.'" TO notifications_maintenance, notifications_runtime');
        DB::unprepared('GRANT notifications_owner TO notifications_maintenance WITH INHERIT FALSE, SET TRUE');
        DB::unprepared('ALTER ROLE notifications_maintenance SET role TO notifications_owner');
        DB::unprepared('ALTER ROLE notifications_maintenance SET search_path TO notifications');
        DB::unprepared('ALTER ROLE notifications_runtime SET search_path TO notifications');
        DB::unprepared('GRANT USAGE ON SCHEMA notifications TO notifications_owner, notifications_runtime');
    }

    private function grantMaintenance(): void
    {
        DB::unprepared('GRANT ALL ON ALL TABLES IN SCHEMA notifications TO notifications_owner');
        DB::unprepared('GRANT ALL ON ALL SEQUENCES IN SCHEMA notifications TO notifications_owner');
        foreach (DB::select("SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'notifications' AND c.relkind IN ('r', 'p')") as $row) {
            DB::statement('ALTER TABLE "'.$row->relname.'" OWNER TO notifications_owner');
        }
    }

    private function switch(?string $role): void
    {
        $username = $role ?? $this->admin['username'];
        $password = $role === null ? $this->admin['password'] : self::password();
        config([
            'database.connections.pgsql.username' => $username,
            'database.connections.pgsql.password' => $password,
        ]);
        DB::purge('pgsql');
        DB::reconnect('pgsql');
    }

    private function pdo(string $user, string $password): PDO
    {
        $connection = config('database.connections.pgsql');
        $pdo = new PDO('pgsql:host='.$connection['host'].';port='.$connection['port'].';dbname='.$connection['database'], $user, $password);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('SET search_path TO notifications');

        return $pdo;
    }

    /** @return resource */
    private function worker()
    {
        $connection = config('database.connections.pgsql');
        $script = <<<'PHP'
<?php
$pdo = new PDO(getenv('PARTITION_MAINTENANCE_DSN'), getenv('PARTITION_MAINTENANCE_USER'), getenv('PARTITION_MAINTENANCE_PASS'));
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('SET search_path TO notifications');
$pdo->exec("SET statement_timeout = '20s'");
echo "READY\n";
flush();
try {
    $pdo->exec('ALTER TABLE notifications DETACH PARTITION notifications_retention_pending CONCURRENTLY');
    echo "DETACHED\n";
} catch (Throwable $e) {
    echo 'ERROR:'.$e->getMessage()."\n";
}
PHP;
        $path = tempnam(sys_get_temp_dir(), 'partition-detach-');
        if ($path === false) {
            $this->fail('temp worker');
        }
        file_put_contents($path, $script);
        $command = [PHP_BINARY, $path];
        $env = [
            'PARTITION_MAINTENANCE_DSN' => 'pgsql:host='.$connection['host'].';port='.$connection['port'].';dbname='.$connection['database'],
            'PARTITION_MAINTENANCE_USER' => 'notifications_maintenance',
            'PARTITION_MAINTENANCE_PASS' => self::password(),
        ];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (! is_resource($process)) {
            $this->fail('worker did not start');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        $deadline = microtime(true) + 5;
        $ready = '';
        do {
            $ready .= (string) fread($pipes[1], 128);
            if (str_contains($ready, 'READY')) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        $this->assertStringContainsString('READY', $ready);

        return $process;
    }
}
