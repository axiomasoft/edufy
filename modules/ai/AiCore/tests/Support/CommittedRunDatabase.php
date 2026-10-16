<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

// A run-owned database is discarded by tools/bin/test. These scenarios need real commits before provider IO.
trait CommittedRunDatabase
{
    use RefreshDatabase;

    protected function connectionsToTransact(): array
    {
        return [];
    }

    public function beginDatabaseTransaction(): void
    {
        // This case commits real rows. Force the next case to rebuild the run-owned DB,
        // including when that next case uses ordinary transactional RefreshDatabase.
        $this->beforeApplicationDestroyed(function (): void {
            RefreshDatabaseState::$migrated = false;
        });
    }
}
