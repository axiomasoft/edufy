<?php

declare(strict_types=1);

namespace Edufy\Runtime\TestsPgsql;

use Edufy\Kernel\Tenancy\ScopeDescriptor;
use Edufy\Runtime\Database\Tenancy\TenantSchoolColumnMetadataCache;
use Edufy\Runtime\Service;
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
use RuntimeException;

final class ScopeDescriptorSqlGuardTest extends TestCase
{
    private const SCHEMA = 'rtpg_scope';

    private const WORKSPACE_A = '01920000-0000-7000-8000-0000000000a1';

    private const WORKSPACE_B = '01920000-0000-7000-8000-0000000000b2';

    private Application $app;

    private Connection $db;

    private bool $ownsSchema = false;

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
        $this->db->statement('create schema '.self::SCHEMA);
        $this->ownsSchema = true;
        $this->db->statement('create table rtpg_crm_deals (id uuid primary key, workspace_id uuid not null, title text not null)');
        $this->db->statement('create table rtpg_crm_templates (id uuid primary key, workspace_id uuid null, title text not null)');
        $this->app->instance(ScopeDescriptor::class, new WorkspaceDescriptor(self::WORKSPACE_A));
    }

    protected function tearDown(): void
    {
        if ($this->ownsSchema) {
            $this->db->statement('drop schema '.self::SCHEMA.' cascade');
        }
        if (! isset($this->app)) {
            return;
        }
        $this->app->flush();
        HandleExceptions::flushState($this);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        foreach (['DB_CONNECTION', 'DB_DATABASE', 'DB_SCHEMA', 'CACHE_STORE', 'SESSION_DRIVER', 'QUEUE_CONNECTION'] as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
    }

    public function test_reads_the_inserted_workspace_deal(): void
    {
        Deal::query()->create(['workspace_id' => self::WORKSPACE_A, 'title' => 'First deal']);
        self::assertSame('First deal', Deal::query()->where('rtpg_crm_deals.workspace_id', self::WORKSPACE_A)->sole()->title);
    }

    public function test_foreign_insert_is_rejected(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cross-scope data access is forbidden.');
        Deal::query()->create(['workspace_id' => self::WORKSPACE_B, 'title' => 'Foreign']);
    }

    public function test_select_requires_a_scope_predicate(): void
    {
        $this->expectException(LogicException::class);
        Deal::query()->get();
    }

    public function test_select_rejects_foreign_scope(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cross-scope data access is forbidden.');
        Deal::query()->where('rtpg_crm_deals.workspace_id', self::WORKSPACE_B)->get();
    }

    public function test_raw_reads_are_denied(): void
    {
        $this->expectException(LogicException::class);
        $this->db->table('rtpg_crm_deals')->get();
    }

    public function test_update_cannot_move_deal_to_another_workspace(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cross-scope data access is forbidden.');
        Deal::query()->where('rtpg_crm_deals.workspace_id', self::WORKSPACE_A)->update(['workspace_id' => self::WORKSPACE_B]);
    }

    public function test_nullable_templates_allow_only_the_scope_disjunction(): void
    {
        $this->app->instance(ScopeDescriptor::class, new WorkspaceDescriptor(null));
        CrmTemplate::query()->create(['workspace_id' => null, 'title' => 'Shared']);
        $this->app->instance(ScopeDescriptor::class, new WorkspaceDescriptor(self::WORKSPACE_A, true));
        CrmTemplate::query()->create(['workspace_id' => self::WORKSPACE_A, 'title' => 'Local']);
        $query = CrmTemplate::query()->where(fn ($q) => $q->where('rtpg_crm_templates.workspace_id', self::WORKSPACE_A)
            ->orWhereNull('rtpg_crm_templates.workspace_id'));

        self::assertSame(['Local', 'Shared'], $query->orderBy('title')->pluck('title')->all());
        $this->expectException(LogicException::class);
        $query->orWhere('title', 'Other')->get();
    }

    public function test_metadata_caches_and_forgets_each_column_of_the_table(): void
    {
        $cache = new TenantSchoolColumnMetadataCache;
        self::assertTrue($cache->hasScopeColumn($this->db, 'rtpg_crm_deals', 'workspace_id'));
        self::assertFalse($cache->hasScopeColumn($this->db, 'rtpg_crm_deals', 'school_id'));
        self::assertSame(2, $cache->count());
        $cache->forgetTable($this->db->getName(), 'rtpg_crm_deals');
        self::assertSame(0, $cache->count());
    }
}

final class Deal extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'rtpg_crm_deals';

    protected $guarded = [];
}

final class CrmTemplate extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'rtpg_crm_templates';

    protected $guarded = [];
}

final readonly class WorkspaceDescriptor implements ScopeDescriptor
{
    public function __construct(private ?string $value, private bool $nullable = false) {}

    public function type(): string
    {
        return 'workspace';
    }

    public function columnName(): ?string
    {
        return 'workspace_id';
    }

    public function storedValue(): ?string
    {
        return $this->value;
    }

    public function allowsNullableScope(): bool
    {
        return $this->nullable;
    }
}
