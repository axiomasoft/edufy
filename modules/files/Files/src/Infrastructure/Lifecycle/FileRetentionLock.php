<?php

declare(strict_types=1);

namespace Files\Infrastructure\Lifecycle;

use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class FileRetentionLock
{
    public function hold(string $id): void
    {
        DB::select(query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', bindings: ['file-retention:'.$id]);
    }

    /** @template T
     * @param callable():T $operation
     * @return T|'busy' */
    public function duringPurge(string $id, callable $operation): mixed
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Provider deletion cannot run in an outer transaction.');
        }
        $connection = DB::connection();
        $key = 'file-retention:'.$id;
        /** @var object{locked:bool} $row */
        $row = $connection->selectOne(query: 'SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS locked', bindings: [$key]);
        $locked = $row->locked;
        if (! $locked) {
            return 'busy';
        }
        try {
            return $operation();
        } finally {
            $connection->select(query: 'SELECT pg_advisory_unlock(hashtextextended(?, 0))', bindings: [$key]);
        }
    }
}
