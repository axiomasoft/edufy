<?php

declare(strict_types=1);

namespace Edufy\Kernel\Database;

use Illuminate\Database\ConnectionInterface;

/**
 * Enforces zero-shared-transaction isolation between intra-service modules unless allowlisted.
 */
final class LocalPortTransactionGuard
{
    /**
     * @param  list<string>  $allowlistedPorts
     */
    public function __construct(
        private readonly array $allowlistedPorts = [],
    ) {}

    public function assertCallAllowed(ConnectionInterface $connection, string $portClass, string $method): void
    {
        if ($connection->transactionLevel() === 0) {
            return;
        }
        $key = $portClass.'::'.$method;
        if (in_array($key, $this->allowlistedPorts, true) || in_array($portClass, $this->allowlistedPorts, true)) {
            return;
        }

        throw new CrossModuleTransactionException(sprintf(
            'Cross-module port call "%s" is forbidden inside an open database transaction (level %d).',
            $key,
            $connection->transactionLevel(),
        ));
    }
}
