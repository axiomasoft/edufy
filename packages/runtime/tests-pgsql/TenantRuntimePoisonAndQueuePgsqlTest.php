<?php

declare(strict_types=1);

namespace Edufy\Runtime\TestsPgsql;

use Edufy\Kernel\Tenancy\BelongsToTenant;
use Edufy\Runtime\Database\Tenancy\TenantSqlTransaction;
use Edufy\Runtime\Service;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Facade;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextReference;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\ContextRestoreFailed;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Laravel\Queue\ContextDispatcher;
use Tenant\Laravel\Queue\ScalarJob;

final class TenantRuntimePoisonAndQueuePgsqlTest extends TestCase
{
    private const A = '01920000-0000-7000-8000-0000000000a1';

    private const B = '01920000-0000-7000-8000-0000000000b2';

    private Application $app;

    private Connection $db;

    private TenantRuntime $runtime;

    protected function setUp(): void
    {
        $run = getenv('TEST_RUN_ID');
        if (! is_string($run) || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $run) !== 1) {
            throw new RuntimeException('Run through tools/bin/test package runtime --suite pgsql.');
        }
        $root = dirname(__DIR__).'/storage/framework/testing/runs/'.$run;
        self::assertSame($run, trim((string) file_get_contents($root.'/.edufy-test-run')));
        self::assertSame('pgsql', getenv('DB_HOST'));
        self::assertSame('5432', getenv('DB_PORT') ?: '5432');
        self::assertEmpty(getenv('DB_URL'));
        $this->app = Service::configure($root, 'public')->create();
        $this->app->instance('edufy.queue.handlers', ['test:mark' => [
            'producer' => 'test:producer', 'purposes' => ['test:job'], 'extensions' => [],
            'admit' => function (array $data): void {
                self::assertSame($data['id'], $this->runtime->current()->context->identity->id);
            },
            'handle' => function (array $data): void {
                $this->db->selectOne("select set_config('edufy.frame_marker', ?, false), pg_advisory_lock(71011)", [$data['id']]);
            },
        ]]);
        $this->app->make(Kernel::class)->bootstrap();
        $database = 'edufy_'.$run.'_test';
        $this->app['config']->set('database.default', 'pgsql');
        $this->app['config']->set('database.connections.pgsql.database', $database);
        $this->app['config']->set('database.connections.pgsql.search_path', 'public');
        $this->db = $this->app['db']->connection();
        $session = $this->db->selectOne(<<<'SQL'
            SELECT current_setting('server_version_num')::int / 10000 AS major, current_database() AS name,
                   shobj_description(oid, 'pg_database') AS marker FROM pg_database WHERE datname = current_database()
            SQL);
        self::assertSame(19, (int) $session->major);
        self::assertSame($database, $session->name);
        self::assertSame('edufy-test-run:'.$run, $session->marker);
        $this->runtime = $this->app->make(TenantRuntime::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->disconnect();
        }
        HandleExceptions::flushState($this);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
    }

    private static function school(string $id): Selection
    {
        return Selection::tenant(new IsolationIdentity('school', $id), new ProfileRef('laravel-scoped', 1));
    }

    public static function restoreFailures(): iterable
    {
        yield 'open transaction' => [true];
        yield 'RESET ALL failure' => [false];
    }

    #[DataProvider('restoreFailures')]
    public function test_dirty_root_poisons_every_subsequent_entry(bool $openTransaction): void
    {
        $purpose = new Purpose('test:job');
        $frame = $this->runtime->enter(self::school(self::A), $purpose);
        if ($openTransaction) {
            $this->db->beginTransaction();
            $expected = 'edufy_open_transaction_on_tenant_restore';
        } else {
            $expected = 'injected RESET ALL failure';
            $this->db->beforeExecuting(static function (string $sql) use ($expected): void {
                if (str_starts_with($sql, 'RESET ALL')) {
                    throw new RuntimeException($expected);
                }
            });
        }
        try {
            $this->runtime->restore($frame);
            self::fail('Expected a failed restore.');
        } catch (ContextRestoreFailed $e) {
            self::assertSame($expected, $e->getPrevious()?->getMessage());
        } finally {
            if ($openTransaction) {
                $this->db->rollBack();
            }
        }
        $this->expectException(RuntimePoisoned::class);
        $this->runtime->enter(self::school(self::B), $purpose);
    }

    public function test_reused_session_releases_locks_and_preserves_sql_and_model_isolation(): void
    {
        $pdo = $this->db->getPdo();
        $this->db->statement('create table rtpg_frame_records (id serial primary key, school_id uuid not null)');
        try {
            $purpose = new Purpose('test:job');
            $this->runtime->run(self::school(self::A), $purpose, function (): void {
                FrameRecord::query()->create(['school_id' => self::A]);
                $this->db->selectOne("select set_config('edufy.frame_marker', 'school_a', false), pg_advisory_lock(71011)");
                try {
                    $this->db->select('select * from rtpg_frame_records');
                    self::fail('Raw access to a scoped carrier escaped the SQL guard.');
                } catch (LogicException $e) {
                    self::assertStringContainsString('allowlist', $e->getMessage());
                }
            });
            $this->runtime->run(self::school(self::B), $purpose, function () use ($pdo): void {
                self::assertSame($pdo, $this->db->getPdo());
                self::assertSame(0, FrameRecord::query()->count());
                self::assertEmpty($this->db->scalar("select current_setting('edufy.frame_marker', true)"));
                self::assertSame(0, (int) $this->db->scalar("select count(*) from pg_locks where pid = pg_backend_pid() and locktype = 'advisory'"));
                self::assertSame('public', $this->db->scalar('select current_schema()'));
                FrameRecord::query()->create(['school_id' => self::B]);
            });
            $this->runtime->run(self::school(self::A), $purpose, fn () => self::assertSame(self::A, FrameRecord::query()->sole()->school_id));
        } finally {
            $this->db->statement('drop table rtpg_frame_records');
        }
    }

    public function test_database_worker_cleans_the_session_on_return_to_its_resident_central_frame(): void
    {
        $config = $this->app['config'];
        $config->set('queue.connections.database.connection', 'pgsql');
        $config->set('queue.connections.database.table', 'rtpg_frame_jobs');
        $this->db->statement('create table rtpg_frame_jobs (id bigserial primary key, queue text, payload text, attempts integer, reserved_at integer, available_at integer, created_at integer)');
        try {
            $dispatcher = $this->app->make(ContextDispatcher::class);
            foreach ([self::A, self::B] as $id) {
                $reference = new ContextReference(['schema' => 'tenant.context/1', 'mode' => 'tenant', 'namespace' => 'school',
                    'isolationId' => $id, 'profileId' => 'laravel-scoped', 'profileVersion' => 1, 'resourceRef' => 'edufy:scoped',
                    'incarnation' => '1', 'routeRevision' => '1', 'extensions' => []]);
                $dispatcher->enqueue($dispatcher->freezeTenant($reference, new Purpose('test:job')),
                    new ScalarJob('test:producer', 'test:mark', ['id' => $id]));
                $job = $this->app['queue']->connection('database')->pop('default');
                self::assertNotNull($job);
                $this->app['queue.worker']->process('database', $job, new WorkerOptions(maxTries: 1));
                self::assertSame(ContextKind::Central, $this->runtime->current()->kind);
                self::assertEmpty($this->db->scalar("select current_setting('edufy.frame_marker', true)"));
                self::assertSame(0, (int) $this->db->scalar("select count(*) from pg_locks where pid = pg_backend_pid() and locktype = 'advisory'"));
            }
        } finally {
            $this->db->statement('drop table rtpg_frame_jobs');
        }
    }

    public function test_real_k1_and_k2_keep_their_login_guards_inside_one_tenant_transaction(): void
    {
        require_once dirname(__DIR__, 3).'/tools/bin/db';
        $pdo = $this->db->getPdo();
        $roles = array_unique(['identity_k1', 'files_k2', ...\EdufyTools\k1Allowlist(), ...\EdufyTools\k2Allowlist()]);
        $createdRoles = [];
        $createdSchemas = [];
        try {
            foreach ($roles as $role) {
                if (! $this->db->scalar('select count(*) from pg_roles where rolname = ?', [$role])) {
                    $pdo->exec('create role '.\EdufyTools\ident($role).' nologin');
                    $createdRoles[] = $role;
                }
            }
            // The installers revoke memberships on their dedicated owner roles.
            self::assertSame(0, (int) $this->db->scalar("select count(*) from pg_auth_members where member in ('identity_k1'::regrole, 'files_k2'::regrole)"));
            foreach (['identity', 'files'] as $schema) {
                $pdo->exec('create schema '.\EdufyTools\ident($schema));
                $createdSchemas[] = $schema;
            }
            ob_start();
            try {
                \EdufyTools\installCanonicalReference($pdo);
                \EdufyTools\installBinding($pdo);
            } finally {
                ob_end_clean();
            }

            $this->runtime->run(self::school(self::A), new Purpose('test:sql'), function () use ($pdo): void {
                $this->app->make(TenantSqlTransaction::class)->run(function (Connection $connection) use ($pdo): void {
                    self::assertSame($pdo, $connection->getPdo());
                    $transaction = $connection->scalar('select pg_current_xact_id()');
                    foreach ([
                        'select identity.assert_canonical_reference_v1(?::uuid)' => 'canonical reference denied',
                        'select files.commit_binding_v1(?::uuid, 1)' => 'binding denied',
                    ] as $sql => $denial) {
                        try {
                            $connection->transaction(fn () => $connection->selectOne($sql, [self::A]));
                            self::fail('The disposable login unexpectedly executed a business capability.');
                        } catch (QueryException $e) {
                            self::assertSame('42501', $e->errorInfo[0]);
                            self::assertStringContainsString($denial, $e->getMessage());
                        }
                    }
                    self::assertSame($transaction, $connection->scalar('select pg_current_xact_id()'));
                    self::assertSame(self::A, $connection->scalar("select current_setting('edufy.tenant_id')"));
                });
            });
        } finally {
            foreach (array_reverse($createdSchemas) as $schema) {
                $pdo->exec('drop schema '.\EdufyTools\ident($schema).' cascade');
            }
            foreach ($createdRoles as $role) {
                $pdo->exec('drop role '.\EdufyTools\ident($role));
            }
        }
    }
}

final class FrameRecord extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'rtpg_frame_records';

    protected $guarded = [];
}
