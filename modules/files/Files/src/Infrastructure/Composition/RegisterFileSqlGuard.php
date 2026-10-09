<?php

declare(strict_types=1);

namespace Files\Infrastructure\Composition;

use Files\Infrastructure\Lifecycle\FileRetentionSqlGuard;
use Illuminate\Database\Events\ConnectionEstablished;

final readonly class RegisterFileSqlGuard
{
    public function __construct(private FileRetentionSqlGuard $guard) {}

    public function handle(ConnectionEstablished $event): void
    {
        $event->connection->beforeExecuting(function (string $sql): void {
            $this->guard->check(sql: $sql);
        });
    }
}
