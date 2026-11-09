<?php

declare(strict_types=1);

namespace Edufy\Testing\TestsPgsql;

use Edufy\Testing\ModuleTestCase;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Support\Facades\DB;

/** Runs only against the disposable compose pgsql with a run-owned database (see phpunit.pgsql.xml). */
final class GuardedDatabaseModuleTest extends ModuleTestCase
{
    protected function moduleProviders(): array
    {
        return [];
    }

    protected function usesDatabase(): bool
    {
        return true;
    }

    public function test_guarded_database_is_the_run_owned_one(): void
    {
        self::assertSame(TestResourceGuard::databaseName(), DB::selectOne('select current_database() as name')->name);
        self::assertSame('edufy-test-run:'.TestResourceGuard::runId(), DB::selectOne("select shobj_description(oid, 'pg_database') as marker from pg_database where datname = current_database()")->marker);
        self::assertSame(TestResourceGuard::storageRoot(), $this->app->storagePath());
    }
}
