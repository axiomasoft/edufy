<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature;

use Carbon\CarbonImmutable;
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
            app(NotificationPartitionMaintenance::class)->purge(at: CarbonImmutable::now('UTC'));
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
            $result = app(NotificationPartitionMaintenance::class)->purge(at: CarbonImmutable::now('UTC'));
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
            $result = app(NotificationPartitionMaintenance::class)->purge(at: CarbonImmutable::now('UTC'));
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
            'status' => 'attached',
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
            $result = app(NotificationPartitionMaintenance::class)->purge(at: CarbonImmutable::now('UTC'));
        } finally {
            $this->switch(null);
        }
        $this->assertGreaterThanOrEqual(1, $result->purged);
        $this->assertNull(DB::selectOne("SELECT to_regclass('notifications_retention_pending') AS relation")->relation);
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
