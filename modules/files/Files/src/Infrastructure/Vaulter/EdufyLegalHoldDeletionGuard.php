<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use Illuminate\Database\Query\Builder;
use LogicException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Contracts\Deletion\DriveContext;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;

final readonly class EdufyLegalHoldDeletionGuard implements NodeDeletionGuard
{
    public function __construct(private VaulterDatabase $database) {}

    public function assertCanDelete(DriveContext $context): void
    {
        if (! in_array($context->operation, ['drive.delete', 'drive.purge', 'node.trash', 'node.purge', 'revision.delete'], true)) {
            throw NodeDeletionBlockedException::forOperation($context->operation, 'unknown_deletion_operation');
        }

        $db = $this->database->connection();
        if ($db->transactionLevel() === 0 || $context->tenantId === null) {
            throw new LogicException('Files deletion requires a locked tenant transaction.');
        }

        $tenantId = (string) $context->tenantId;
        $driveId = (string) $context->driveId;
        $nodeIds = array_map(static fn (int|string $id): string => (string) $id, $context->nodeIds);
        $scope = ['tenant_id' => $tenantId, 'drive_id' => $driveId];

        $subtreeIds = $nodeIds;
        if ($nodeIds !== []) {
            $placeholders = implode(',', array_fill(0, count($nodeIds), '?'));
            $ancestors = $db->select(<<<SQL
                WITH RECURSIVE ancestors(id, parent_id) AS (
                    SELECT id, parent_id FROM v_nodes
                    WHERE tenant_id = ? AND drive_id = ? AND id IN ($placeholders)
                    UNION
                    SELECT n.id, n.parent_id FROM v_nodes n JOIN ancestors a ON n.id = a.parent_id
                    WHERE n.tenant_id = ? AND n.drive_id = ?
                )
                SELECT id FROM ancestors
                SQL, [$tenantId, $driveId, ...$nodeIds, $tenantId, $driveId]);
            $subtreeIds = array_values(array_unique([...array_column($ancestors, 'id'), ...$nodeIds]));
        }

        $hold = $db->table('att_legal_holds')->where($scope)
            ->where('status', 'active')->whereNull('released_at')
            ->where(static fn (Builder $until) => $until->whereNull('hold_until')->orWhereRaw('clock_timestamp() < hold_until'))
            ->where(function (Builder $targets) use ($driveId, $nodeIds, $subtreeIds): void {
                $targets->where(static fn (Builder $drive) => $drive->where('target_kind', 'drive')->where('target_id', $driveId));
                if ($nodeIds === []) {
                    $this->driveTargets($targets);
                } else {
                    $this->targets($targets, [
                        'subtree' => $subtreeIds,
                        'node' => $nodeIds,
                    ]);
                    $targets->orWhere(static fn (Builder $target) => $target->where('target_kind', 'file')
                        ->whereExists(static fn (Builder $file) => $file->from('v_files')
                            ->whereColumn('v_files.id', 'att_legal_holds.target_id')
                            ->join('v_nodes', 'v_nodes.id', '=', 'v_files.node_id')
                            ->whereColumn('v_nodes.tenant_id', 'att_legal_holds.tenant_id')
                            ->whereColumn('v_nodes.drive_id', 'att_legal_holds.drive_id')
                            ->whereIn('v_nodes.id', $nodeIds)));
                    $targets->orWhere(static fn (Builder $target) => $target->where('target_kind', 'revision')
                        ->whereExists(static fn (Builder $rev) => $rev->from('v_file_revisions')
                            ->join('v_files', 'v_files.id', '=', 'v_file_revisions.file_id')
                            ->whereColumn('v_file_revisions.id', 'att_legal_holds.target_id')
                            ->join('v_nodes', 'v_nodes.id', '=', 'v_files.node_id')
                            ->whereColumn('v_nodes.tenant_id', 'att_legal_holds.tenant_id')
                            ->whereColumn('v_nodes.drive_id', 'att_legal_holds.drive_id')
                            ->whereIn('v_nodes.id', $nodeIds)));
                }
            })->orderBy('id')->sharedLock()->first(['reason']);

        if ($hold !== null) {
            throw NodeDeletionBlockedException::forOperation($context->operation, (string) $hold->reason);
        }

        // Actions call the guard before removing revision rows and roll back grant cleanup with the deletion.
        $grants = $db->table('att_document_stream_grants')->where($scope);
        match ($context->operation) {
            'drive.delete', 'drive.purge' => $grants->delete(),
            // Vaulter exposes only the node for revision.delete. Revoke its grants together.
            'node.purge', 'revision.delete' => $grants->whereIn('node_id', $nodeIds)->delete(),
            'node.trash' => null,
        };
    }

    /** @param array<string, list<string>> $idsByKind */
    private function targets(Builder $query, array $idsByKind): void
    {
        foreach ($idsByKind as $kind => $ids) {
            if ($ids !== []) {
                $query->orWhere(static fn (Builder $target) => $target->where('target_kind', $kind)->whereIn('target_id', $ids));
            }
        }
    }

    private function driveTargets(Builder $query): void
    {
        $query->orWhere(static fn (Builder $target) => $target->whereIn('target_kind', ['subtree', 'node'])
            ->whereExists(static fn (Builder $node) => $node->from('v_nodes')
                ->whereColumn('v_nodes.id', 'att_legal_holds.target_id')
                ->whereColumn('v_nodes.drive_id', 'att_legal_holds.drive_id')
                ->whereColumn('v_nodes.tenant_id', 'att_legal_holds.tenant_id')));
        $query->orWhere(static fn (Builder $target) => $target->where('target_kind', 'file')
            ->whereExists(static fn (Builder $file) => $file->from('v_files')
                ->join('v_nodes', 'v_nodes.id', '=', 'v_files.node_id')
                ->whereColumn('v_files.id', 'att_legal_holds.target_id')
                ->whereColumn('v_nodes.drive_id', 'att_legal_holds.drive_id')
                ->whereColumn('v_nodes.tenant_id', 'att_legal_holds.tenant_id')));
        $query->orWhere(static fn (Builder $target) => $target->where('target_kind', 'revision')
            ->whereExists(static fn (Builder $revision) => $revision->from('v_file_revisions')
                ->join('v_files', 'v_files.id', '=', 'v_file_revisions.file_id')
                ->join('v_nodes', 'v_nodes.id', '=', 'v_files.node_id')
                ->whereColumn('v_file_revisions.id', 'att_legal_holds.target_id')
                ->whereColumn('v_nodes.drive_id', 'att_legal_holds.drive_id')
                ->whereColumn('v_nodes.tenant_id', 'att_legal_holds.tenant_id')));
    }
}
