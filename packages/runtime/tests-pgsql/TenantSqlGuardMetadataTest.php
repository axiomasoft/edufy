<?php

declare(strict_types=1);

namespace Edufy\Runtime\TestsPgsql;

use Edufy\Kernel\Tenancy\BelongsToRelatedTenant;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Edufy\Kernel\Tenancy\RelatedTenantRecord;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Edufy\Runtime\Database\Tenancy\TenantSchoolColumnMetadataCache;
use Edufy\Runtime\Service;
use Edufy\Runtime\StateMachine\NamedStateMachine;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Facades\Facade;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * Review A F1 / T5(4), owner decision R1 (2026-10-09): the generic tenant SQL guard and its metadata cache, ported from
 * the legacy tests/Feature/Platform/Tenancy/TenantSqlGuardMetadataTest.php (assertions kept; the foreign User/School/
 * SchoolEnrollment models are replaced by this package's own carriers). Runs on the run-owned PostgreSQL only:
 *   TEST_RUN_ID=<id> tools/bin/test package runtime --suite pgsql
 */
final class TenantSqlGuardMetadataTest extends TestCase
{
    private const SCHEMA = 'rtpg';

    private const SCHOOL_A = '01920000-0000-7000-8000-0000000000a1';

    private const SCHOOL_B = '01920000-0000-7000-8000-0000000000b2';

    private Application $app;

    private Connection $db;

    protected function setUp(): void
    {
        $run = getenv('TEST_RUN_ID');
        if (! is_string($run) || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $run) !== 1) {
            throw new RuntimeException('TEST_RUN_ID is required: run through tools/bin/test package runtime --suite pgsql.');
        }
        $root = dirname(__DIR__).'/storage/framework/testing/runs/'.$run;
        if (trim((string) @file_get_contents($root.'/.edufy-test-run')) !== $run) {
            throw new RuntimeException("Run storage {$root} is missing its marker: run through tools/bin/test.");
        }
        if (getenv('DB_HOST') !== 'pgsql' || (getenv('DB_PORT') ?: '5432') !== '5432' || (string) getenv('DB_URL') !== '') {
            throw new RuntimeException('Only the disposable test PostgreSQL pgsql:5432 is accepted.');
        }
        $database = 'edufy_'.$run.'_test';
        foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => $database, 'DB_SCHEMA' => self::SCHEMA,
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        $this->app = Service::configure(basePath: $root, id: self::SCHEMA)->create();
        $this->app->useStoragePath($root);
        $this->app->make(HttpKernel::class)->bootstrap();
        $this->db = $this->app['db']->connection();

        // Fail closed before any DDL: the connection must be the run's own marked database.
        $actual = $this->db->selectOne("select current_database() as name, shobj_description(oid, 'pg_database') as marker from pg_database where datname = current_database()");
        if ($actual === null || $actual->name !== $database || $actual->marker !== 'edufy-test-run:'.$run) {
            throw new RuntimeException("Not the run-owned database {$database}: nothing is created.");
        }
        $this->db->statement('create schema if not exists '.self::SCHEMA);
        $this->db->statement('create table if not exists rtpg_accounts (id uuid primary key, name text)');
        $this->db->statement('create table if not exists rtpg_enrollments (id uuid primary key, school_id uuid not null, student text, counter integer not null default 10, touched_at timestamptz)');
        $this->db->statement('create table if not exists rtpg_related_direct (id uuid primary key, school_id uuid not null, counter integer not null default 10)');
        $this->db->statement('create table if not exists rtpg_related_children (id uuid primary key, enrollment_id uuid not null references rtpg_enrollments(id), counter integer not null default 10)');
    }

    protected function tearDown(): void
    {
        $this->db->statement('drop schema if exists '.self::SCHEMA.' cascade');
        $this->app->flush();
        HandleExceptions::flushState($this);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        foreach (['DB_CONNECTION', 'DB_DATABASE', 'DB_SCHEMA', 'CACHE_STORE', 'SESSION_DRIVER', 'QUEUE_CONNECTION'] as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }

    public function test_does_not_repeat_pg_catalog_lookups_for_three_reads_after_warmup(): void
    {
        Account::query()->create(['name' => 'a']);
        Account::query()->count();

        self::assertSame(0, $this->probes(function (): void {
            Account::query()->count();
            Account::query()->count();
            Account::query()->count();
        }));
    }

    public function test_invalidates_metadata_cache_after_ddl_on_the_same_connection(): void
    {
        $cache = $this->app->make(TenantSchoolColumnMetadataCache::class);
        $cache->hasSchoolColumn(connection: $this->db, table: 'rtpg_accounts');

        $this->db->statement("comment on table rtpg_accounts is 'p16.14 metadata'");

        self::assertGreaterThanOrEqual(1, $this->probes(fn () => $cache->hasSchoolColumn(connection: $this->db, table: 'rtpg_accounts')));
    }

    public function test_keeps_metadata_cache_memory_bounded(): void
    {
        $cache = $this->app->make(TenantSchoolColumnMetadataCache::class);
        for ($index = 0; $index < TenantSchoolColumnMetadataCache::LIMIT + 5; $index++) {
            $cache->hasSchoolColumn(connection: $this->db, table: 'p1614_absent_'.$index);
        }

        self::assertSame(TenantSchoolColumnMetadataCache::LIMIT, $cache->count());
    }

    public function test_fails_closed_when_the_connection_has_no_schema_search_path(): void
    {
        $cache = $this->app->make(TenantSchoolColumnMetadataCache::class);
        $property = new ReflectionProperty($this->db, 'config');
        $original = $property->getValue($this->db);
        $property->setValue($this->db, ['search_path' => ''] + $original);

        try {
            $cache->hasSchoolColumn(connection: $this->db, table: 'rtpg_accounts');
            self::fail('metadata lookup without search_path was allowed');
        } catch (LogicException $e) {
            self::assertSame('Кэш metadata SQL требует явный search_path.', $e->getMessage());
        } finally {
            $property->setValue($this->db, $original);
        }
    }

    public function test_caches_school_id_metadata_across_repeated_scoped_reads_on_the_same_table(): void
    {
        $tenant = $this->app->make(TenantContext::class);
        $tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn () => Enrollment::query()->create(['school_id' => self::SCHOOL_A, 'student' => 's']));

        $probes = $this->probes(fn () => $tenant->runFor(new TenantKey('school', self::SCHOOL_A), function (): void {
            Enrollment::query()->count();
            Enrollment::query()->count();
            Enrollment::query()->count();
        }));

        self::assertLessThanOrEqual(2, $probes);
    }

    public function test_invalidates_metadata_cache_after_explicit_table_forget(): void
    {
        $cache = $this->app->make(TenantSchoolColumnMetadataCache::class);
        $cache->hasSchoolColumn(connection: $this->db, table: 'rtpg_enrollments');
        $cache->forgetTable(connectionName: (string) $this->db->getName(), table: 'rtpg_enrollments');

        self::assertGreaterThanOrEqual(1, $this->probes(fn () => $cache->hasSchoolColumn(connection: $this->db, table: 'rtpg_enrollments')));
    }

    public function test_does_not_leak_school_permissions_when_worker_context_switches_a_then_b_then_cleared(): void
    {
        $tenant = $this->app->make(TenantContext::class);
        $tenant->runFor(new TenantKey('school', self::SCHOOL_A), function (): void {
            Enrollment::query()->create(['school_id' => self::SCHOOL_A, 'student' => 's']);
            self::assertSame(1, Enrollment::query()->count());
        });
        $tenant->runFor(new TenantKey('school', self::SCHOOL_B), fn () => self::assertSame(0, Enrollment::query()->count()));
        try {
            $tenant->runFor(new TenantKey('school', self::SCHOOL_A), fn () => throw new RuntimeException('worker failed'));
            self::fail('the worker exception was swallowed');
        } catch (RuntimeException $e) {
            self::assertSame('worker failed', $e->getMessage());
        }
        $tenant->clear();

        $this->expectException(LogicException::class);
        $tenant->key()->storedId();
    }

    public function test_still_denies_raw_school_table_access_outside_eloquent_and_registered_owners(): void
    {
        $this->app->make(TenantContext::class)->runFor(new TenantKey('school', self::SCHOOL_A), function (): void {
            try {
                $this->db->table('rtpg_enrollments')->where('school_id', self::SCHOOL_A)->count();
                self::fail('raw access to a school carrier was allowed');
            } catch (LogicException $e) {
                self::assertSame('Raw-доступ к школьному носителю вне allowlist запрещён.', $e->getMessage());
            }
        });
    }

    public function test_registers_the_named_state_machine_as_a_write_owner(): void
    {
        $registry = $this->app->make(TenantSqlWriteOwnerRegistry::class);

        self::assertTrue($registry->allowsFrame(NamedStateMachine::class, 'writeStatus'));
        self::assertTrue($registry->allowsFrame(NamedStateMachine::class, 'writeState'));
        self::assertFalse($registry->allowsFrame('Some\\Other', 'write'));
    }

    public function test_bulk_counter_touch_and_force_delete_never_change_the_other_school(): void
    {
        $tenant = $this->app->make(TenantContext::class);
        foreach ([self::SCHOOL_A, self::SCHOOL_B] as $school) {
            $tenant->runFor(new TenantKey('school', $school), fn () => Enrollment::query()->create(['school_id' => $school, 'student' => 's']));
        }
        $tenant->runFor(new TenantKey('school', self::SCHOOL_A), function (): void {
            self::assertSame(1, Enrollment::withoutGlobalScopes()->increment('counter', 2));
            self::assertSame(1, Enrollment::withoutGlobalScopes()->decrement('counter', 1));
            self::assertSame(1, Enrollment::withoutGlobalScopes()->incrementEach(['counter' => 4]));
            self::assertSame(1, Enrollment::withoutGlobalScopes()->decrementEach(['counter' => 2]));
            self::assertSame(1, Enrollment::withoutGlobalScopes()->touch('touched_at'));
            self::assertSame(13, Enrollment::query()->sole()->counter);
            self::assertNotNull(Enrollment::query()->sole()->touched_at);
        });
        $tenant->runFor(new TenantKey('school', self::SCHOOL_B), function (): void {
            self::assertSame(10, Enrollment::query()->sole()->counter);
            self::assertNull(Enrollment::query()->sole()->touched_at);
        });
        $tenant->runFor(new TenantKey('school', self::SCHOOL_A), function (): void {
            self::assertSame(1, Enrollment::withoutGlobalScopes()->forceDelete());
            self::assertSame(0, Enrollment::query()->count());
        });
        $tenant->runFor(new TenantKey('school', self::SCHOOL_B), fn () => self::assertSame(1, Enrollment::query()->count()));
    }

    public function test_related_counter_extras_cannot_move_a_child_to_another_schools_parent(): void
    {
        $tenant = $this->app->make(TenantContext::class);
        $parents = [];
        foreach ([self::SCHOOL_A, self::SCHOOL_B] as $school) {
            $parents[$school] = $tenant->runFor(new TenantKey('school', $school), function () use ($school): string {
                $parent = Enrollment::query()->create(['school_id' => $school, 'student' => 'related']);
                RelatedChild::query()->create(['enrollment_id' => $parent->id]);

                return $parent->id;
            });
        }
        $tenant->runFor(new TenantKey('school', self::SCHOOL_A), function () use ($parents): void {
            foreach (['increment', 'decrement', 'incrementEach', 'decrementEach'] as $method) {
                try {
                    $builder = RelatedChild::query();
                    $extra = ['enrollment_id' => $parents[self::SCHOOL_B]];
                    str_ends_with($method, 'Each') ? $builder->$method(['counter' => 1], $extra) : $builder->$method('counter', 1, $extra);
                    self::fail($method.' moved a child to another school.');
                } catch (LogicException $exception) {
                    self::assertSame('Related-school parent is outside the current school.', $exception->getMessage());
                }
            }
            $extra = ['enrollment_id' => $parents[self::SCHOOL_A]];
            self::assertSame(1, RelatedChild::query()->increment('counter', 2, $extra));
            self::assertSame(1, RelatedChild::query()->decrement('counter', 1, $extra));
            self::assertSame(1, RelatedChild::query()->incrementEach(['counter' => 4], $extra));
            self::assertSame(1, RelatedChild::query()->decrementEach(['counter' => 2], $extra));
            self::assertSame(13, RelatedChild::query()->sole()->counter);
            self::assertSame($parents[self::SCHOOL_A], RelatedChild::query()->sole()->enrollment_id);
        });
        $tenant->runFor(new TenantKey('school', self::SCHOOL_B), function () use ($parents): void {
            self::assertSame(10, RelatedChild::query()->sole()->counter);
            self::assertSame($parents[self::SCHOOL_B], RelatedChild::query()->sole()->enrollment_id);
        });
    }

    public function test_related_force_delete_removes_only_current_school_direct_and_child_rows(): void
    {
        $tenant = $this->app->make(TenantContext::class);
        foreach ([self::SCHOOL_A, self::SCHOOL_B] as $school) {
            $tenant->runFor(new TenantKey('school', $school), function () use ($school): void {
                $parent = Enrollment::query()->create(['school_id' => $school, 'student' => 'related']);
                RelatedChild::query()->create(['enrollment_id' => $parent->id]);
                RelatedDirect::query()->create(['school_id' => $school]);
            });
        }
        $tenant->runFor(new TenantKey('school', self::SCHOOL_A), function (): void {
            self::assertSame(1, RelatedChild::query()->forceDelete());
            self::assertSame(1, RelatedDirect::query()->forceDelete());
            self::assertSame(0, RelatedChild::query()->count());
            self::assertSame(0, RelatedDirect::query()->count());
        });
        $tenant->runFor(new TenantKey('school', self::SCHOOL_B), function (): void {
            self::assertSame(1, RelatedChild::query()->count());
            self::assertSame(1, RelatedDirect::query()->count());
        });
    }

    private function probes(callable $operation): int
    {
        $probes = 0;
        $this->db->listen(function ($query) use (&$probes): void {
            if (str_contains($query->sql, 'pg_attribute') || str_contains($query->sql, 'information_schema.columns')) {
                $probes++;
            }
        });
        $operation();

        return $probes;
    }
}

final class Account extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'rtpg_accounts';

    protected $guarded = [];
}

final class Enrollment extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $table = 'rtpg_enrollments';

    protected $guarded = [];
}

final class RelatedDirect extends Model implements RelatedTenantRecord
{
    use BelongsToRelatedTenant, HasUuids;

    public $timestamps = false;

    protected $table = 'rtpg_related_direct';

    protected $guarded = [];

    public static function schoolRelation(): array
    {
        return ['school_id', null];
    }
}

final class RelatedChild extends Model implements RelatedTenantRecord
{
    use BelongsToRelatedTenant, HasUuids;

    public $timestamps = false;

    protected $table = 'rtpg_related_children';

    protected $guarded = [];

    public static function schoolRelation(): array
    {
        return ['enrollment_id', Enrollment::class];
    }
}
