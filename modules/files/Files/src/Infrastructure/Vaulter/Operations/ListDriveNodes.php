<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Operations;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Files\Domain\Retention\StatutoryRetentionCalculator;
use Illuminate\Support\Str;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\ValueObjects\Access\Actor;

final readonly class ListDriveNodes
{
    public function __construct(
        private VaulterDatabase $database,
        private EnsureCrmVaultFolder $vault,
        private OperationGuard $access,
        private VerifyDocumentIntegrity $integrity,
    ) {}

    public function execute(array $payload, string $environment, Actor $actor, string $correlation): array
    {
        return $this->database->transaction(function () use ($payload, $environment, $actor, $correlation): array {
            $drive = $this->vault->drive($payload['drive_profile'], $payload['owner_ref'], $environment)
                ?? throw new WireException(ErrorCode::NotFound);
            $context = DriveContext::for($drive, $actor, $correlation);
            $parent = Node::query()->whereKey($payload['parent_node_id'] ?? $drive->root_node_id)
                ->where(['drive_id' => $drive->id, 'kind' => NodeKind::Folder->value])->whereNull('trashed_at')->first()
                ?? throw new WireException(ErrorCode::NotFound);
            $this->access->authorize($context, Ability::View, $parent);
            $cursor = $payload['cursor'] ?? null;
            if ($cursor !== null && ! Str::isUuid($cursor)) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/cursor', 'reason' => 'invalid_cursor']]);
            }
            $query = $parent->children()->whereIn('kind', ['folder', 'file', 'document'])
                ->when(! ($payload['include_trashed'] ?? false), static fn ($query) => $query->whereNull('trashed_at'))
                ->when($cursor !== null, static fn ($query) => $query->where('id', '>', $cursor));
            $visible = [];
            foreach ($query->lazyById(100)->chunk(100) as $nodes) {
                foreach ($this->access->visible($context, $nodes) as $node) {
                    $visible[] = $node;
                    if (count($visible) > $payload['limit']) {
                        break 2;
                    }
                }
            }
            $more = count($visible) > $payload['limit'];
            if ($more) {
                array_pop($visible);
            }

            return [
                'drive_id' => (string) $drive->id, 'items' => array_map($this->item(...), $visible),
                'next_cursor' => $more ? (string) end($visible)->id : null,
            ];
        });
    }

    private function item(Node $node): array
    {
        $revision = $node->file()->first()?->currentRevision()->first();
        $blob = $revision?->blob()->first();

        return [
            'node_id' => (string) $node->id, 'parent_node_id' => (string) $node->parent_id, 'kind' => $node->kind->value,
            'name' => $node->name, 'content_type' => $node->mime_type,
            'size_bytes' => $node->kind === NodeKind::Folder ? null : $node->size_bytes,
            'revision_id' => $revision?->id, 'blob_ref' => $blob === null ? null : 'vaulter:'.$blob->id,
            'encrypted' => $blob?->encryption_key_id !== null, 'scan_status' => VerifyDocumentIntegrity::scanStatus($revision),
            'active_legal_hold_until' => VerifyDocumentIntegrity::holdUntil($this->integrity->activeHold($node, $revision)),
            'updated_at' => StatutoryRetentionCalculator::timestamp(DateTimeImmutable::createFromInterface($node->updated_at)),
        ];
    }
}
