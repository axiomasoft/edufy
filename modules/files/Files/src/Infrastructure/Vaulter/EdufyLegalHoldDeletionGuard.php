<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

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

        $holdBase = static fn () => $db->table('att_legal_holds')->where($scope)
            ->where('status', 'active')->whereNull('released_at');
        $holds = [];
        $targetQueries = [
            ['target_kind' => 'drive', 'ids' => [$driveId]],
        ];
        if ($nodeIds === []) {
            $driveNodeIds = $db->table('v_nodes')->where($scope)->pluck('id')->all();
            $driveFileIds = $db->table('v_files')->join('v_nodes', 'v_nodes.id', '=', 'v_files.node_id')
                ->where('v_nodes.tenant_id', $tenantId)->where('v_nodes.drive_id', $driveId)
                ->pluck('v_files.id')->all();
            $driveRevIds = $db->table('v_file_revisions')
                ->join('v_files', 'v_files.id', '=', 'v_file_revisions.file_id')
                ->join('v_nodes', 'v_nodes.id', '=', 'v_files.node_id')
                ->where('v_nodes.tenant_id', $tenantId)->where('v_nodes.drive_id', $driveId)
                ->pluck('v_file_revisions.id')->all();
            if ($driveNodeIds !== []) {
                $targetQueries[] = ['target_kind' => 'subtree', 'ids' => $driveNodeIds];
                $targetQueries[] = ['target_kind' => 'node', 'ids' => $driveNodeIds];
            }
            if ($driveFileIds !== []) {
                $targetQueries[] = ['target_kind' => 'file', 'ids' => $driveFileIds];
            }
            if ($driveRevIds !== []) {
                $targetQueries[] = ['target_kind' => 'revision', 'ids' => $driveRevIds];
            }
        } else {
            if ($subtreeIds !== []) {
                $targetQueries[] = ['target_kind' => 'subtree', 'ids' => $subtreeIds];
            }
            $targetQueries[] = ['target_kind' => 'node', 'ids' => $nodeIds];
            $fileIds = $db->table('v_files')->join('v_nodes', 'v_nodes.id', '=', 'v_files.node_id')
                ->where('v_nodes.tenant_id', $tenantId)->where('v_nodes.drive_id', $driveId)
                ->whereIn('v_nodes.id', $nodeIds)->pluck('v_files.id')->all();
            $revIds = $db->table('v_file_revisions')
                ->join('v_files', 'v_files.id', '=', 'v_file_revisions.file_id')
                ->join('v_nodes', 'v_nodes.id', '=', 'v_files.node_id')
                ->where('v_nodes.tenant_id', $tenantId)->where('v_nodes.drive_id', $driveId)
                ->whereIn('v_nodes.id', $nodeIds)->pluck('v_file_revisions.id')->all();
            if ($fileIds !== []) {
                $targetQueries[] = ['target_kind' => 'file', 'ids' => $fileIds];
            }
            if ($revIds !== []) {
                $targetQueries[] = ['target_kind' => 'revision', 'ids' => $revIds];
            }
        }
        $nowDb = $db->selectOne('SELECT clock_timestamp() AS now_ts')->now_ts;
        foreach ($targetQueries as $spec) {
            foreach ([
                $holdBase()->where('target_kind', $spec['target_kind'])->whereIn('target_id', $spec['ids'])->whereNull('hold_until'),
                $holdBase()->where('target_kind', $spec['target_kind'])->whereIn('target_id', $spec['ids'])->where('hold_until', '>', $nowDb),
            ] as $branch) {
                $candidate = $branch->orderBy('id')->sharedLock()->first(['id', 'reason']);
                if ($candidate !== null) {
                    $holds[(string) $candidate->id] = $candidate;
                }
            }
        }
        ksort($holds, SORT_STRING);
        $hold = $holds === [] ? null : reset($holds);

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
}
