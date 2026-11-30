<?php

declare(strict_types=1);

namespace Files\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierRule;
use Files\Infrastructure\Composition\FilesRunDatabase;
use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use Files\Infrastructure\Vaulter\VaulterFileBytes;
use Illuminate\Database\Connection;
use LogicException;
use Vaulter\Events\Outbox\OutboxStore;
use Vaulter\Media\Cas\BlobPinStore;
use Vaulter\Tenancy\TenancyBypass;

final class FilesVaulterCarrierRule implements TenantSqlCarrierRule
{
    public function tables(): array
    {
        return ['v_outbox', 'v_outbox_consumers', 'v_outbox_deliveries', 'v_idempotency_keys', 'v_blobs', 'v_blob_references'];
    }

    public function decide(string $sql, array $bindings, string $table, array $frames, Connection $connection, TenantContext $tenant): bool
    {
        // The SQL policies enforce direct and parent-FK predicates, including reads by blob id.
        if ($connection->getConfig('username') === 'files_maintenance' && app()->runningInConsole()
            && app(TenancyBypass::class)->active()) {
            // A dedicated maintenance login starts as files_owner and can collect orphan blobs across tenants.
            return true;
        }
        $resolver = app(EdufyVaulterTenantResolver::class);
        $runtimeLogin = $connection->getConfig('username') === 'files_runtime'
            || (app()->environment('testing') && FilesRunDatabase::admits($connection));
        if (!$runtimeLogin || $connection->transactionLevel() === 0
            || $connection->scalar("SELECT current_setting('vaulter.tenant_id', true)") !== $resolver->current()) {
            throw new LogicException('Files Vaulter SQL requires the active Files tenant transaction.');
        }
        $callers = array_column($frames, 'class');
        $allowed = match ($table) {
            'v_outbox', 'v_blobs', 'v_idempotency_keys' => true, // Direct tenant predicates enforced by PostgreSQL.
            'v_outbox_consumers' => app()->runningInConsole() && $resolver->toDomainTenantRef() === 'platform:installation'
                && in_array(OutboxStore::class, $callers, true),
            'v_outbox_deliveries' => in_array(OutboxStore::class, $callers, true),
            'v_blob_references' => in_array(BlobPinStore::class, $callers, true) || in_array(VaulterFileBytes::class, $callers, true),
            default => false,
        };
        return $allowed ?: throw new LogicException('Vaulter parent or worker context is required.');
    }
}
