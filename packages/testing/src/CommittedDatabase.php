<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

/** Real commits on a run-owned disposable database; rebuild next case instead of rolling back live data. */
trait CommittedDatabase
{
    use RefreshDatabase;

    protected function connectionsToTransact(): array
    {
        return [];
    }

    public function beginDatabaseTransaction(): void
    {
        $this->beforeApplicationDestroyed(function (): void {
            RefreshDatabaseState::$migrated = false;
        });
    }
}
