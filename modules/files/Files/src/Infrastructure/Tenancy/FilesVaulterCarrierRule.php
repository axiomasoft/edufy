<?php

declare(strict_types=1);

namespace Files\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierRule;
use Files\Infrastructure\Composition\FilesRunDatabase;
use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use Files\Infrastructure\Vaulter\VaulterFileBytes;
use Files\Infrastructure\Vaulter\VaulterQueueHandler;
use Illuminate\Database\Connection;
use LogicException;
use Vaulter\Events\Outbox\OutboxStore;
use Vaulter\Media\Cas\BlobPinStore;
use Vaulter\Tenancy\TenancyBypass;

final class FilesVaulterCarrierRule implements TenantSqlCarrierRule
{
    private const array UUID_TENANT_TABLES = [
        'v_outbox', 'v_blobs', 'v_drives', 'v_nodes', 'v_files', 'v_file_revisions',
        'v_scan_policy_states', 'v_scan_obligations', 'v_scan_backfill_runs', 'v_scan_evidence',
        'v_node_grants', 'v_node_shares', 'v_node_user_states', 'v_upload_sessions',
        'v_activity', 'v_drive_change_heads', 'v_drive_changes', 'v_node_comments',
        'v_documents', 'v_document_revisions', 'att_legal_holds', 'att_document_stream_grants',
    ];

    private const array CHILD_PARENTS = [
        'v_outbox_deliveries' => 'v_outbox',
        'v_blob_references' => 'v_blobs',
        'v_file_revision_blobs' => 'v_file_revisions',
        'v_scan_requests' => 'v_scan_obligations',
        'v_upload_parts' => 'v_upload_sessions',
        'v_document_payloads' => 'v_documents',
        'v_document_sync_states' => 'v_documents',
        'v_document_revision_payloads' => 'v_document_revisions',
        'v_document_revision_sync_states' => 'v_document_revisions',
    ];

    public function tables(): array
    {
        return [...self::UUID_TENANT_TABLES, 'v_idempotency_keys', ...array_keys(self::CHILD_PARENTS), 'v_outbox_consumers'];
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
        $scoped = $connection->transactionLevel() > 0
            || (preg_match('/^\s*select\b/i', $sql) === 1 && array_any($frames, static fn (array $frame): bool =>
                ($frame['class'] ?? null) === VaulterQueueHandler::class && $frame['function'] === 'dispatchScan'));
        if (!$runtimeLogin || !$scoped
            || $connection->scalar("SELECT current_setting('vaulter.tenant_id', true)") !== $resolver->current()) {
            throw new LogicException('Files Vaulter SQL requires the active Files tenant scope.');
        }
        $callers = array_column($frames, 'class');
        $allowed = match ($table) {
            'v_outbox_consumers' => app()->runningInConsole() && $resolver->toDomainTenantRef() === 'platform:installation'
                && in_array(OutboxStore::class, $callers, true),
            'v_outbox_deliveries' => in_array(OutboxStore::class, $callers, true),
            'v_blob_references' => in_array(BlobPinStore::class, $callers, true) || in_array(VaulterFileBytes::class, $callers, true),
            default => in_array($table, self::UUID_TENANT_TABLES, true) || $table === 'v_idempotency_keys'
                || $this->usesParent($table, $sql, $callers),
        };
        return $allowed ?: throw new LogicException('Vaulter parent or worker context is required.');
    }

    private function usesParent(string $table, string $sql, array $callers): bool
    {
        $parent = self::CHILD_PARENTS[$table] ?? null;
        if ($parent === null) {
            return false;
        }

        // Host queries name the parent. Package relations may select the child by its
        // FK after scoping the parent. PostgreSQL checks that FK for either call path.
        return preg_match('/\b(?:from|join)\s+(?:"?files"?\.)?"?'.$parent.'"?\b/i', $sql) === 1
            || array_any($callers, static fn (string $caller): bool =>
                str_starts_with($caller, 'Vaulter\\Drive\\') || str_starts_with($caller, 'Vaulter\\Documents\\'));
    }
}
