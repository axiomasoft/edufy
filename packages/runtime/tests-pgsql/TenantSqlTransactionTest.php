<?php

declare(strict_types=1);

namespace Edufy\Runtime\TestsPgsql;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Database\Tenancy\TenantSqlPolicyRegistry;
use Edufy\Runtime\Database\Tenancy\TenantSqlTransaction;
use Edufy\Runtime\RuntimeServiceProvider;
use Edufy\Runtime\ServiceIdentity;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TenantSqlTransactionTest extends TestCase
{
    private const SCHOOL_A = '01920000-0000-7000-8000-0000000000a1';

    private const SCHOOL_B = '01920000-0000-7000-8000-0000000000b2';

    private const ISOLATION = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY';

    private Application $app;

    private Connection $db;

    private TenantContext $tenant;

    private TenantSqlTransaction $tx;

    protected function setUp(): void
    {
        $this->app = new Application(dirname(__DIR__));
        (new LoadConfiguration)->bootstrap($this->app);
        $this->app->instance(ServiceIdentity::class, new ServiceIdentity('school'));
        $this->app->register(DatabaseServiceProvider::class);
        $this->app->register(RuntimeServiceProvider::class);
        $config = $this->app['config'];
        $config->set('database.default', 'pgsql');
        // The package suite provides its database name through TEST_RUN_ID; direct runtime LOGINs use DB_DATABASE.
        if (! getenv('DB_DATABASE') && ($run = getenv('TEST_RUN_ID'))) {
            $config->set('database.connections.pgsql.database', 'edufy_'.$run.'_test');
        }
        $this->db = $this->app['db']->connection();
        $this->tenant = $this->app->make(TenantContext::class);
        $this->tx = $this->app->make(TenantSqlTransaction::class);
    }

    protected function tearDown(): void
    {
        $this->app->flush();
        Container::setInstance(null);
    }

    public function test_commit_and_rollback_clear_both_settings_before_reuse(): void
    {
        $pdo = $this->db->getPdo();
        $session = $this->db->selectOne(<<<'SQL'
            SELECT current_setting('server_version_num')::int / 10000 AS major,
                   session_user AS login, current_user AS role, current_database() AS db,
                   shobj_description(oid, 'pg_database') AS marker
            FROM pg_database WHERE datname = current_database()
            SQL);
        self::assertSame(19, (int) $session->major);
        if (! str_ends_with($session->login, '_runtime')) {
            $run = getenv('TEST_RUN_ID');
            self::assertNotEmpty($run, 'Use a runtime LOGIN or the run-owned runtime pgsql suite.');
            self::assertSame('edufy_'.$run.'_test', $session->db);
            self::assertSame('edufy-test-run:'.$run, $session->marker);
        } else {
            self::assertSame($session->login, $session->role);
        }
        $school = new TenantKey('school', self::SCHOOL_A);
        $rollback = new RuntimeException('roll back school A');
        try {
            $this->tenant->runFor($school, fn () => $this->tx->run(function () use ($rollback): never {
                self::assertTrue($this->tx->isActive());
                $this->assertSettings('school', self::SCHOOL_A);
                throw $rollback;
            }, expected: $school));
            self::fail('The rollback exception was swallowed.');
        } catch (RuntimeException $e) {
            self::assertSame($rollback, $e);
        }
        $this->assertFinished();

        $result = $this->tenant->runFor(new TenantKey('school', self::SCHOOL_B), fn () => $this->tx->run(function (Connection $conn) use ($pdo): int {
            self::assertSame($pdo, $conn->getPdo());
            $this->assertSettings('school', self::SCHOOL_B);

            return $conn->transactionLevel();
        }));
        self::assertSame(1, $result);
        $this->assertFinished();

        $this->tenant->runFor(TenantKey::platform(), fn () => $this->tx->run(fn () => $this->assertSettings('platform', '')));
        $this->assertFinished();
    }

    public function test_nested_savepoint_reapplies_settings_and_rollback_preserves_outer_tenant(): void
    {
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn () => $this->tx->run(function (): void {
            $this->assertSettings('school', self::SCHOOL_A);
            $this->db->statement("SELECT set_config('edufy.tenant_id', '', true)");
            $this->tx->run(function (Connection $conn): void {
                self::assertSame(2, $conn->transactionLevel());
                $this->assertSettings('school', self::SCHOOL_A);
            });

            $rollback = new RuntimeException('roll back savepoint');
            try {
                $this->tx->run(function (Connection $conn) use ($rollback): never {
                    $conn->statement("SELECT set_config('edufy.tenant_id', '', true)");
                    throw $rollback;
                });
                self::fail('The savepoint exception was swallowed.');
            } catch (RuntimeException $e) {
                self::assertSame($rollback, $e);
            }

            self::assertTrue($this->tx->isActive());
            self::assertSame(1, $this->db->transactionLevel());
            $this->assertSettings('school', self::SCHOOL_A);
        }));
        $this->assertFinished();
    }

    public function test_cross_tenant_switches_are_rejected_before_sql(): void
    {
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn () => $this->tx->run(function (): void {
            foreach ([new TenantKey('school', self::SCHOOL_B), TenantKey::platform()] as $other) {
                $this->db->enableQueryLog();
                $this->db->flushQueryLog();
                try {
                    $this->tenant->runFor($other, fn () => $this->tx->run(fn () => self::fail('Tenant switch succeeded.')));
                    self::fail('Expected a cross-tenant exception.');
                } catch (LogicException $e) {
                    self::assertStringStartsWith('Cross-tenant SQL transaction switch is forbidden', $e->getMessage());
                }
                self::assertSame([], $this->db->getQueryLog());
                $this->assertSettings('school', self::SCHOOL_A);
            }
        }));
        $this->assertFinished();
    }

    public function test_isolation_precedes_settings_and_cannot_change_inside_savepoint(): void
    {
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn () => $this->tx->run(function (Connection $conn): void {
            self::assertSame('repeatable read', $conn->scalar('SHOW transaction_isolation'));
            self::assertSame('on', $conn->scalar('SHOW transaction_read_only'));
            $this->assertSettings('school', self::SCHOOL_A);
            try {
                $this->tx->run(fn () => self::fail('Nested isolation accepted.'), isolationSql: self::ISOLATION);
                self::fail('Expected a nested isolation exception.');
            } catch (LogicException $e) {
                self::assertStringContainsString('isolation level cannot be changed', $e->getMessage());
            }
        }, isolationSql: self::ISOLATION));
        $this->assertFinished();
    }

    public function test_expected_mismatch_precedes_transaction_start(): void
    {
        $this->db->beforeStartingTransaction(fn () => self::fail('Started SQL transaction for another school.'));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Доступ к другому контуру запрещён.');
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn () => $this->tx->run(
            fn () => self::fail('Entered the callback for another school.'),
            expected: new TenantKey('school', self::SCHOOL_B),
        ));
    }

    public function test_unmanaged_postgres_transaction_cannot_inherit_tenant_settings(): void
    {
        $this->db->transaction(function (): void {
            try {
                $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn () => $this->tx->run(fn () => self::fail('Leaked tenant into the caller transaction.')));
                self::fail('Expected an unmanaged transaction exception.');
            } catch (LogicException $e) {
                self::assertStringContainsString('must own the outer PostgreSQL transaction', $e->getMessage());
            }
            self::assertSame(1, $this->db->transactionLevel());
            $this->assertSettings(null, null);
        });
    }

    public function test_joining_an_existing_transaction_restores_its_scope(): void
    {
        $school = new TenantKey('school', self::SCHOOL_A);
        $this->tenant->runFor($school, fn () => $this->db->transaction(function (): void {
            $this->tx->run(fn () => $this->assertSettings('school', self::SCHOOL_A), joinExisting: true);
            $this->assertSettings(null, null);

            $rollback = new RuntimeException('Calendar read failed.');
            try {
                $this->tx->run(fn () => throw $rollback, joinExisting: true);
            } catch (RuntimeException $error) {
                self::assertSame($rollback, $error);
            }
            $this->assertSettings(null, null);
            $this->db->selectOne("SELECT set_config('edufy.tenant_type', 'school', true), set_config('edufy.tenant_id', ?, true)", [self::SCHOOL_B]);
            try {
                $this->tx->run(fn () => self::fail('Overwrote ambient tenancy.'), joinExisting: true);
                self::fail('Expected a cross-tenant exception.');
            } catch (LogicException $error) {
                self::assertStringContainsString('Cross-tenant', $error->getMessage());
            }
            $this->assertSettings('school', self::SCHOOL_B);
        }));
        $this->assertFinished();
    }

    public function test_sqlite_enforces_tenant_and_pdo_identity_on_named_connection(): void
    {
        $this->app['config']->set('database.connections.other', ['driver' => 'sqlite', 'database' => ':memory:']);
        $this->tenant->runFor(new TenantKey('school', self::SCHOOL_A), function (): void {
            try {
                $this->tx->run(function (Connection $conn): void {
                    self::assertTrue($this->tx->isActive('other'));
                    self::assertFalse($this->tx->isActive());
                    try {
                        $this->tenant->runFor(TenantKey::platform(), fn () => $this->tx->run(fn () => self::fail('Tenant switch succeeded.'), connectionName: 'other'));
                        self::fail('Expected a cross-tenant exception.');
                    } catch (LogicException $e) {
                        self::assertStringStartsWith('Cross-tenant SQL transaction switch is forbidden', $e->getMessage());
                    }
                    $original = $conn->getPdo();
                    $this->app['db']->reconnect('other');
                    self::assertNotSame($original, $conn->getPdo());
                    $this->tx->run(fn () => self::fail('Accepted replacement PDO.'), connectionName: 'other');
                }, connectionName: 'other', isolationSql: self::ISOLATION);
                self::fail('Reconnect was accepted.');
            } catch (LogicException $e) {
                self::assertStringContainsString('reconnected inside an active TenantSqlTransaction', $e->getMessage());
            }
            self::assertFalse($this->tx->isActive('other'));
        });
    }

    public function test_container_resets_tenant_scope_and_preserves_policy_registry(): void
    {
        self::assertSame($this->tx, $this->app->make(TenantSqlTransaction::class));
        $registry = $this->app->make(TenantSqlPolicyRegistry::class);
        $registry->register(' Calendar_Days ');
        $registry->register('other', 'club', 'club_id');
        self::assertTrue($registry->has(' CALENDAR_DAYS '));
        self::assertNull($registry->policyFor('missing'));
        self::assertSame(['tenant_type' => 'school', 'column' => 'school_id'], $registry->policyFor('Calendar_Days'));
        self::assertSame([
            'calendar_days' => ['tenant_type' => 'school', 'column' => 'school_id'],
            'other' => ['tenant_type' => 'club', 'column' => 'club_id'],
        ], $registry->all());

        foreach ([[' ', 'school', 'school_id'], ['t', '', 'school_id'], ['t', 'school', ' ']] as $invalid) {
            try {
                $registry->register(...$invalid);
                self::fail('Registered an empty policy field.');
            } catch (InvalidArgumentException) {
                self::assertCount(2, $registry->all());
            }
        }

        $this->app->forgetScopedInstances();
        self::assertNotSame($this->tenant, $this->app->make(TenantContext::class));
        self::assertNotSame($this->tx, $this->app->make(TenantSqlTransaction::class));
        self::assertSame($registry, $this->app->make(TenantSqlPolicyRegistry::class));
    }

    private function assertFinished(): void
    {
        self::assertFalse($this->tx->isActive());
        self::assertSame(0, $this->db->transactionLevel());
        $this->assertSettings(null, null);
    }

    private function assertSettings(?string $type, ?string $id): void
    {
        $row = $this->db->selectOne(
            "SELECT current_setting('edufy.tenant_type', true) AS type, current_setting('edufy.tenant_id', true) AS id",
            [],
            false,
        );
        // PostgreSQL may return NULL for an unknown GUC and '' once it has been used.
        self::assertSame([$type ?? '', $id ?? ''], [$row->type ?? '', $row->id ?? '']);
    }
}
