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

    /** @var SplObjectStorage<Connection, array{key: string, pdoId: ?int}> */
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
        bool $joinExisting = false,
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

            return $connection->transaction(function (Connection $conn) use ($key, $callback): mixed {
                $this->applyLocalSettings($conn, $key->type, $key->storedId());

                return $callback($conn);
            });
        }

        $ambient = $connection->getDriverName() === 'pgsql' && $connection->transactionLevel() > 0;
        if ($ambient && (! $joinExisting || $isolationSql !== null)) {
            throw new LogicException('TenantSqlTransaction must own the outer PostgreSQL transaction.');
        }

        return $connection->transaction(function (Connection $conn) use ($key, $signature, $isolationSql, $callback, $ambient): mixed {
            // SET LOCAL survives a successful savepoint. Preserve the enclosing operation's scope.
            $previous = $ambient ? $conn->selectOne(
                'SELECT pg_catalog.current_setting(?, true) AS type, pg_catalog.current_setting(?, true) AS id',
                [self::GUC_TENANT_TYPE, self::GUC_TENANT_ID],
                false,
            ) : null;
            if ($previous !== null && (($previous->type ?? '') !== '' || ($previous->id ?? '') !== '')
                && [$previous->type, $previous->id ?? ''] !== [$key->type, $key->storedId() ?? '']) {
                throw new LogicException('Cross-tenant SQL transaction switch is forbidden.');
            }
            if ($isolationSql !== null && $conn->getDriverName() === 'pgsql') {
                $conn->statement($isolationSql);
            }

            $this->applyLocalSettings($conn, $key->type, $key->storedId());
            // Keep the original PDO alive so a replacement cannot reuse its spl_object_id during the callback.
            $pdo = $conn->getRawPdo();
            $this->active[$conn] = [
                'key' => $signature,
                'pdoId' => $pdo instanceof PDO ? spl_object_id($pdo) : null,
            ];
            try {
                $result = $callback($conn);
                if ($previous !== null) {
                    $this->applyLocalSettings($conn, $previous->type ?? '', $previous->id);
                }

                return $result;
            } finally {
                unset($this->active[$conn]);
            }
        });
    }

    public function isActive(?string $connectionName = null): bool
    {
        return isset($this->active[$this->db->connection($connectionName)]);
    }

    private function applyLocalSettings(Connection $connection, string $type, ?string $id): void
    {
        if ($connection->getDriverName() === 'pgsql') {
            $connection->selectOne(
                'SELECT pg_catalog.set_config(?, ?, true), pg_catalog.set_config(?, ?, true)',
                [self::GUC_TENANT_TYPE, $type, self::GUC_TENANT_ID, $id ?? ''],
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
