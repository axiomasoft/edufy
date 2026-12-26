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
use Vaulter\Collaboration\Revocation\PermissionVersions;
use Vaulter\Drive\Access\AccessResolver;
use Vaulter\Events\Outbox\OutboxStore;
use Vaulter\Events\Outbox\OutboxWriter;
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
        'v_derivative_intents',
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

    public const array SATELLITE_UUID_TABLES = [
        'v_document_exchange_jobs', 'v_document_sections',
        'v_document_releases', 'v_document_release_sources', 'v_approved_layout_snapshots',
        'v_document_revision_pins', 'v_document_comment_anchors',
        'v_document_suggestions', 'v_document_comment_states',
        'v_document_revision_holds', 'v_document_revision_approvals', 'v_document_revision_approval_sources',
        'v_sheets_commands', 'v_sheets_exchange_jobs',
        'v_sheets_exchange_admissions', 'v_collaboration_client_ids',
        'v_collaboration_commands', 'v_ai_text_commands',
        'v_ai_text_projection_heads', 'v_ai_text_blocks',
        'v_ai_run_delegations',
    ];

    public const array SATELLITE_TEXT_TABLES = [
        'v_ai_read_tokens', 'v_ai_search_pages',
        'v_ai_proposals', 'v_ai_owner_routes',
        'v_ai_runs', 'v_ai_chat_sessions',
        'v_ai_chat_rules', 'v_ai_chat_summaries',
        'v_ai_channel_sessions', 'v_ai_provider_secrets',
    ];

    /** Each row is visible through the referenced RLS-protected parent. */
    public const array SATELLITE_PARENTS = [
        'v_sheets_projection_builds' => ['v_documents', 'document_id', 'id'],
        'v_sheets_projection_heads' => ['v_documents', 'document_id', 'id'],
        'v_collaboration_heads' => ['v_documents', 'document_id', 'id'],
        'v_collaboration_updates' => ['v_documents', 'document_id', 'id'],
        'v_collaboration_receipts' => ['v_documents', 'document_id', 'id'],
        'v_sheets_realtime_links' => ['v_documents', 'document_id', 'id'],
        'v_sheets_projection_sheets' => ['v_sheets_projection_builds', 'build_id', 'id'],
        'v_sheets_projection_tables' => ['v_sheets_projection_builds', 'build_id', 'id'],
        'v_sheets_projection_columns' => ['v_sheets_projection_builds', 'build_id', 'id'],
        'v_sheets_projection_rows' => ['v_sheets_projection_builds', 'build_id', 'id'],
        'v_sheets_projection_cells' => ['v_sheets_projection_builds', 'build_id', 'id'],
        'v_ai_search_items' => ['v_ai_search_pages', 'snapshot_id', 'snapshot_id'],
        'v_ai_proposal_payloads' => ['v_ai_proposals', 'proposal_id', 'proposal_id'],
        'v_ai_dispatches' => ['v_ai_owner_routes', 'proposal_id', 'proposal_id'],
        'v_ai_run_inputs' => ['v_ai_runs', 'run_id', 'run_id'],
        'v_ai_run_steps' => ['v_ai_runs', 'run_id', 'run_id'],
        'v_ai_tool_calls' => ['v_ai_runs', 'run_id', 'run_id'],
        'v_ai_chat_messages' => ['v_ai_chat_sessions', 'session_id', 'session_id'],
        'v_ai_chat_events' => ['v_ai_chat_sessions', 'session_id', 'session_id'],
        'v_ai_text_command_evidence' => ['v_ai_text_commands', 'receipt_id', 'receipt_id'],
    ];

    public function tables(): array
    {
        return [...self::UUID_TENANT_TABLES, 'v_idempotency_keys', ...array_keys(self::CHILD_PARENTS), 'v_outbox_consumers',
            ...self::SATELLITE_UUID_TABLES, ...self::SATELLITE_TEXT_TABLES, ...array_keys(self::SATELLITE_PARENTS),
            'v_collaboration_permission_versions', 'att_retiring_permission_scopes'];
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
        $ancestorRead = preg_match('/^\s*with\s+recursive\b/i', $sql) === 1
            && array_any($frames, static fn (array $frame): bool => ($frame['class'] ?? null) === AccessResolver::class && $frame['function'] === 'ancestorChain');
        $scoped = $connection->transactionLevel() > 0
            || (($ancestorRead || preg_match('/^\s*select\b/i', $sql) === 1)
                && array_any($frames, static fn (array $frame): bool => (($frame['class'] ?? null) === VaulterQueueHandler::class && $frame['function'] === 'dispatchScan')
                    || (($frame['class'] ?? null) === EdufyVaulterTenantResolver::class && $frame['function'] === 'withinSchoolSession')));
        if (! $runtimeLogin || ! $scoped
            || $connection->scalar("SELECT current_setting('vaulter.tenant_id', true)") !== $resolver->current()) {
            throw new LogicException('Files Vaulter SQL requires the active Files tenant scope.');
        }
        $callers = array_column($frames, 'class');
        $allowed = match ($table) {
            // Only database triggers maintain the retiring scopes; package code reads the counter.
            'att_retiring_permission_scopes' => false,
            'v_outbox_consumers' => app()->runningInConsole() && $resolver->toDomainTenantRef() === 'platform:installation'
                && in_array(OutboxStore::class, $callers, true),
            'v_outbox_deliveries' => in_array(OutboxStore::class, $callers, true)
                || (in_array(OutboxWriter::class, $callers, true) && preg_match('/^\s*insert\b/i', $sql) === 1),
            'v_blob_references' => in_array(BlobPinStore::class, $callers, true) || in_array(VaulterFileBytes::class, $callers, true),
            'v_collaboration_permission_versions' => $this->permissionScope($sql, $bindings, $frames, $connection, $resolver),
            default => in_array($table, self::SATELLITE_UUID_TABLES, true) || in_array($table, self::SATELLITE_TEXT_TABLES, true)
                || isset(self::SATELLITE_PARENTS[$table]) || in_array($table, self::UUID_TENANT_TABLES, true) || $table === 'v_idempotency_keys'
                || $this->usesParent($table, $sql, $callers),
        };

        return $allowed ?: throw new LogicException('Vaulter parent or worker context is required.');
    }

    private function permissionScope(string $sql, array $bindings, array $frames, Connection $db, EdufyVaulterTenantResolver $resolver): bool
    {
        if ($resolver->toDomainTenantRef() === 'platform:installation' && app()->runningInConsole()) {
            return true;
        }
        if (array_any($frames, static fn ($f) => ($f['class'] ?? '') === PermissionVersions::class
            && ($f['function'] ?? '') === 'current') && preg_match('/^\s*select\b/i', $sql)) {
            $drive = $bindings[0] ?? '';
            $driveUuid = is_string($drive) && str_starts_with($drive, 'drive:') ? substr($drive, 6) : '';
            $verified = $driveUuid !== '' && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $driveUuid) === 1
                && in_array('global', $bindings, true)
                && $db->table('v_drives')->where('tenant_id', $resolver->current())->where('id', $driveUuid)->exists();
            if ($verified) {
                $db->selectOne("SELECT set_config('files.permission_drive', ?, ?)", [substr($drive, 6), $db->transactionLevel() > 0 ? 'true' : 'false']);
            }

            return $verified;
        }

        // All other package reads and writes use a single tenant-owned scope. Raw
        // queries cannot widen it to include the shared global counter.
        return in_array(PermissionVersions::class, array_column($frames, 'class'), true)
            && ! in_array('global', $bindings, true) && ! str_contains(strtolower($sql), 'global');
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
            || array_any($callers, static fn (string $caller): bool => str_starts_with($caller, 'Vaulter\\Drive\\') || str_starts_with($caller, 'Vaulter\\Documents\\'));
    }
}
