<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Illuminate\Support\Facades\DB;

/** One scheduler replica holds the platform-schema advisory lock. The other changes nothing. */
final class SchedulerLease
{
    public function tryAcquire(string $name): bool
    {
        /** @var object{locked: bool} $row */
        $row = DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS locked', ['platform:scheduler:'.$name]);

        return (bool) $row->locked;
    }

    public function release(string $name): void
    {
        DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', ['platform:scheduler:'.$name]);
    }
}
