<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Edufy\Testing\Postgres\TestDatabaseBaseline;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * Real commits on a run-owned disposable database.
 *
 * Uses TestDatabaseBaseline to restore the freshly migrated multi-schema state via
 * TRUNCATE + COPY + setval instead of running migrate:fresh before every test method.
 * Falls back transparently to migrate:fresh whenever schema DDL drift is detected.
 */
trait CommittedDatabase
{
    use RefreshDatabase {
        refreshTestDatabase as private migrateAndBeginTransaction;
    }

    protected function connectionsToTransact(): array
    {
        return [];
    }

    protected function refreshTestDatabase(): void
    {
        $default = $this->app->make('db')->connection();
        if ($default instanceof Connection) {
            if (RefreshDatabaseState::$migrated && ! TestDatabaseBaseline::isPristine($default)) {
                RefreshDatabaseState::$migrated = false;
            }
            if (! RefreshDatabaseState::$migrated && TestDatabaseBaseline::restore($default)) {
                RefreshDatabaseState::$migrated = true;
            }
        }

        $migrating = ! RefreshDatabaseState::$migrated;
        $this->migrateAndBeginTransaction();

        if ($migrating && $default instanceof Connection) {
            TestDatabaseBaseline::capture($default);
        }
    }

    public function beginDatabaseTransaction(): void
    {
        $this->beforeApplicationDestroyed(function (): void {
            $default = $this->app->make('db')->connection();
            if ($default instanceof Connection && $default->transactionLevel() === 0 && TestDatabaseBaseline::restore($default)) {
                return;
            }
            RefreshDatabaseState::$migrated = false;
        });
    }
}
