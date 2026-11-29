<?php

declare(strict_types=1);

namespace Edufy\Runtime\Database\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PDO;
use SplObjectStorage;

final class TenantSqlTransaction
{
    public const string GUC_TENANT_TYPE = 'edufy.tenant_type';

    public const string GUC_TENANT_ID = 'edufy.tenant_id';

    /** @var SplObjectStorage<Connection, array{key: string, pdoId: ?int, depth: int}> */
    private readonly SplObjectStorage $active;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly DatabaseManager $db,
    ) {
        $this->active = new SplObjectStorage;
    }

    /**
     * Run a short local SQL operation. Network calls belong outside this transaction.
     * Supply trusted SET TRANSACTION SQL when the operation needs a specific isolation level.
     *
     * @template T
     *
     * @param  callable(Connection): T  $callback
     * @return T
     */
    public function run(
        callable $callback,
        ?TenantKey $expected = null,
        ?string $connectionName = null,
        ?string $isolationSql = null,
    ): mixed {
        if ($expected !== null) {
            $this->tenant->assertKey($expected);
        }

        $key = $this->tenant->key();
        $signature = $key->type.':'.($key->storedId() ?? '');
        $connection = $this->db->connection($connectionName);

        if (isset($this->active[$connection])) {
            $state = $this->active[$connection];
            if ($state['key'] !== $signature) {
                throw new LogicException("Cross-tenant SQL transaction switch is forbidden ({$state['key']} -> {$signature}).");
            }
            if ($isolationSql !== null) {
                throw new LogicException('Transaction isolation level cannot be changed inside a nested TenantSqlTransaction.');
            }
            if ($state['pdoId'] !== null && $this->pdoId($connection) !== $state['pdoId']) {
                throw new LogicException('Database connection reconnected inside an active TenantSqlTransaction.');
            }

            $this->active[$connection] = ['depth' => $state['depth'] + 1] + $state;
            try {
                return $connection->transaction(function (Connection $conn) use ($key, $callback): mixed {
                    $this->applyLocalSettings($conn, $key);

                    return $callback($conn);
                });
            } finally {
                $this->active[$connection] = $state;
            }
        }

        if ($connection->getDriverName() === 'pgsql' && $connection->transactionLevel() > 0) {
            // A successful savepoint would leave our SET LOCAL settings in the caller's transaction.
            throw new LogicException('TenantSqlTransaction must own the outer PostgreSQL transaction.');
        }

        return $connection->transaction(function (Connection $conn) use ($key, $signature, $isolationSql, $callback): mixed {
            if ($isolationSql !== null && $conn->getDriverName() === 'pgsql') {
                $conn->statement($isolationSql);
            }

            $this->applyLocalSettings($conn, $key);
            // Keep the original PDO alive so a replacement cannot reuse its spl_object_id during the callback.
            $pdo = $conn->getRawPdo();
            $this->active[$conn] = [
                'key' => $signature,
                'pdoId' => $pdo instanceof PDO ? spl_object_id($pdo) : null,
                'depth' => 1,
            ];
            try {
                return $callback($conn);
            } finally {
                unset($this->active[$conn]);
            }
        });
    }

    public function isActive(?string $connectionName = null): bool
    {
        return isset($this->active[$this->db->connection($connectionName)]);
    }

    private function applyLocalSettings(Connection $connection, TenantKey $key): void
    {
        if ($connection->getDriverName() === 'pgsql') {
            $connection->selectOne(
                'SELECT pg_catalog.set_config(?, ?, true), pg_catalog.set_config(?, ?, true)',
                [self::GUC_TENANT_TYPE, $key->type, self::GUC_TENANT_ID, $key->storedId() ?? ''],
                false,
            );
        }
    }

    private function pdoId(Connection $connection): ?int
    {
        $pdo = $connection->getRawPdo();

        return $pdo instanceof PDO ? spl_object_id($pdo) : null;
    }
}
