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
        $db = $this->database->connection();
        if ($db->transactionLevel() === 0 || $context->tenantId === null) {
            throw new LogicException('Files deletion requires a locked tenant transaction.');
        }

        $tenantId = (string) $context->tenantId;
        $driveId = (string) $context->driveId;
        $nodeIds = array_values(array_map(static fn (int|string $id): string => (string) $id, $context->nodeIds));
        $scope = ['tenant_id' => $tenantId, 'drive_id' => $driveId];

        $hold = $db->table('att_legal_holds')->where($scope)
            ->where('status', 'active')->whereNull('released_at')
            ->where(static fn (Builder $until) => $until->whereNull('hold_until')->orWhereRaw('clock_timestamp() < hold_until'))
            ->where(function (Builder $targets) use ($driveId, $nodeIds, $context): void {
                $targets->where(static fn (Builder $drive) => $drive->where('target_kind', 'drive')->where('target_id', $driveId));
                if ($nodeIds === []) {
                    $this->driveTargets($targets);
                } else {
                    $this->targets($targets, [
                        'subtree' => $nodeIds,
                        'node' => $nodeIds,
                    ]);
                    $targets->orWhere(static fn (Builder $target) => $target->where('target_kind', 'file')
                        ->whereExists(static fn (Builder $file) => $file->from('v_files')
                            ->whereColumn('v_files.id', 'att_legal_holds.target_id')
                            ->whereIn('v_files.node_id', $nodeIds)));
                    $targets->orWhere(static fn (Builder $target) => $target->where('target_kind', 'revision')
                        ->whereExists(static fn (Builder $rev) => $rev->from('v_file_revisions')
                            ->join('v_files', 'v_files.id', '=', 'v_file_revisions.file_id')
                            ->whereColumn('v_file_revisions.id', 'att_legal_holds.target_id')
                            ->whereIn('v_files.node_id', $nodeIds)));
                }
            })->orderBy('id')->sharedLock()->first(['reason', 'hold_until']);

        if ($hold !== null) {
            throw NodeDeletionBlockedException::forOperation($context->operation, (string) $hold->reason);
        }

        // Actions call the guard before removing revision rows and roll back grant cleanup with the deletion.
        $grants = $db->table('att_document_stream_grants')->where($scope);
        match ($context->operation) {
            'delete_drive', 'purge_drive_finish', 'purge_drive' => $grants->delete(),
            'purge_node' => $nodeIds !== [] ? $grants->whereIn('node_id', $nodeIds)->delete() : null,
            'delete_file_revision' => $nodeIds !== [] ? $grants->whereIn('node_id', $nodeIds)->delete() : null,
            default => null,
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
