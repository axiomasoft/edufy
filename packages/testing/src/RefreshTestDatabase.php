<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Edufy\Testing\Postgres\TestDatabaseBaseline;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * RefreshDatabase backed by TestDatabaseBaseline.
 *
 * When a previous test committed outside the wrapping transaction, restores the captured
 * migrated baseline (TRUNCATE + COPY + setval) instead of re-running migrate:fresh.
 */
trait RefreshTestDatabase
{
    use RefreshDatabase {
        refreshTestDatabase as private migrateAndBeginTransaction;
    }

    protected function refreshTestDatabase(): void
    {
        if (RefreshDatabaseState::$migrated && ! $this->databaseIsPristine()) {
            RefreshDatabaseState::$migrated = false;
        }
        if (! RefreshDatabaseState::$migrated && $this->restoreDatabaseBaselines()) {
            RefreshDatabaseState::$migrated = true;
        }

        $migrating = ! RefreshDatabaseState::$migrated;
        $this->migrateAndBeginTransaction();

        if ($migrating) {
            foreach ($this->baselineConnections() as $connection) {
                TestDatabaseBaseline::capture($connection);
            }
        }
    }

    private function databaseIsPristine(): bool
    {
        foreach ($this->baselineConnections() as $connection) {
            if (! TestDatabaseBaseline::isPristine($connection)) {
                return false;
            }
        }

        return true;
    }

    private function restoreDatabaseBaselines(): bool
    {
        foreach ($this->baselineConnections() as $connection) {
            if (! TestDatabaseBaseline::restore($connection)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<Connection> */
    private function baselineConnections(): array
    {
        $database = $this->app->make('db');
        $connections = [];
        foreach (array_unique([...$this->connectionsToTransact(), $database->getDefaultConnection()]) as $name) {
            $connection = $database->connection($name);
            if ($connection instanceof Connection) {
                $connections[] = $connection;
            }
        }

        return $connections;
    }
}
