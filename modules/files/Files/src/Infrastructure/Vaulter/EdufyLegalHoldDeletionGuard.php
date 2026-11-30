<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use LogicException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Contracts\Security\NodeDeletionGuard;
use Vaulter\Drive\Data\Security\NodeDeletionCheck;
use Vaulter\Drive\Exceptions\Security\NodeDeletionBlockedException;

final readonly class EdufyLegalHoldDeletionGuard implements NodeDeletionGuard
{
    public function __construct(private VaulterDatabase $database) {}

    public function assertDeletable(NodeDeletionCheck $check): void
    {
        $db = $this->database->connection();
        if ($db->transactionLevel() === 0 || $check->tenantId === null) {
            throw new LogicException('Files deletion requires a locked tenant transaction.');
        }

        $scope = ['tenant_id' => $check->tenantId, 'drive_id' => $check->driveId];
        $hold = $db->table('att_legal_holds')->where($scope)
            ->where('status', 'active')->whereNull('released_at')
            ->where(static fn (Builder $until) => $until->whereNull('hold_until')->orWhereRaw('clock_timestamp() < hold_until'))
            ->where(function (Builder $targets) use ($check): void {
                $targets->where(static fn (Builder $drive) => $drive->where('target_kind', 'drive')->where('target_id', $check->driveId));
                match ($check->operation) {
                    'delete_drive', 'purge_drive_finish' => $this->driveTargets($targets),
                    'trash_node', 'purge_node' => $this->targets($targets, [
                        'subtree' => array_values(array_unique([...$check->ancestorNodeIds, ...$check->affectedNodeIds])),
                        'node' => $check->affectedNodeIds,
                        'file' => $check->affectedFileIds,
                        'revision' => $check->affectedRevisionIds,
                    ]),
                    'delete_file_revision' => $this->targets($targets, [
                        'subtree' => [...$check->ancestorNodeIds, $check->nodeId],
                        'node' => [$check->nodeId],
                        'file' => [$check->fileId],
                        'revision' => [$check->revisionId],
                    ]),
                    default => throw new NodeDeletionBlockedException('unknown_deletion_operation'),
                };
            })->orderBy('id')->sharedLock()->first(['reason', 'hold_until']);

        if ($hold !== null) {
            throw new NodeDeletionBlockedException($hold->reason, $hold->hold_until === null ? null : new DateTimeImmutable($hold->hold_until));
        }

        // Actions call the guard before removing revision rows and roll back grant cleanup with the deletion.
        $grants = $db->table('att_document_stream_grants')->where($scope);
        match ($check->operation) {
            'delete_drive', 'purge_drive_finish' => $grants->delete(),
            'purge_node' => $grants->whereIn('node_id', $check->affectedNodeIds)->delete(),
            'delete_file_revision' => $grants->where('revision_id', $check->revisionId)->delete(),
            'trash_node' => null,
        };
    }

    /** @param array<string, list<?string>> $idsByKind */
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
