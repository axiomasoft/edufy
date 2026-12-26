<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tenancy;

use Billing\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierRule;
use Illuminate\Database\Connection;
use LogicException;

final class BillingBilliumCarrierRule implements TenantSqlCarrierRule
{
    public function tables(): array
    {
        $tables = [];
        foreach (config('edufy-billing-host.rls.scope_groups') as $group) {
            array_push($tables, ...($group['tables'] ?? array_keys($group['parents'])));
        }

        return $tables;
    }

    public function decide(string $sql, array $bindings, string $table, array $frames, Connection $connection, TenantContext $tenant): bool
    {
        $login = $connection->getConfig('username');
        $maintenance = $connection->getName() === 'commerce_maintenance' && $login === 'commerce_maintenance';
        $migration = $connection->getName() === 'pgsql' && app()->runningInConsole()
            && in_array($login, ['commerce_migrator', 'commerce_maintenance'], true);
        if ($maintenance || $migration) {
            OwnerAdmission::require('commerce.migrations.execute');

            return true;
        }
        if ($connection->getName() === config('billium.connection') && $connection->transactionLevel() > 0
            && $connection->getConfig('username') === 'commerce_runtime') {
            // The host's seller policies run under the non-owner LOGIN, including for FK-only children.
            return true;
        }
        throw new LogicException('Billium tenant SQL requires the scoped runtime transaction');
    }
}
