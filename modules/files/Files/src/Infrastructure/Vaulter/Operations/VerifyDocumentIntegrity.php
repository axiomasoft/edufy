<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Operations;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Files\Domain\Retention\StatutoryRetentionCalculator;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Enums\Access\Ability;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Repositories\NodeReadRepository;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\ValueObjects\Access\Actor;

final readonly class VerifyDocumentIntegrity
{
    public function __construct(
        private VaulterDatabase $database,
        private EnsureCrmVaultFolder $vault,
        private OperationGuard $access,
        private BlobStore $blobs,
        private NodeReadRepository $tree,
    ) {}

    public function execute(array $payload, string $environment, Actor $actor, string $correlation): array
    {
        [$node, $revision, $blob, $hold, $stream] = $this->database->transaction(function () use ($payload, $environment, $actor, $correlation): array {
            $node = Node::query()->whereKey($payload['node_id'])->whereNull('trashed_at')->first()
                ?? throw new WireException(ErrorCode::Forbidden);
            $drive = $this->vault->find((string) $node->drive_id, $environment);
            $this->access->authorize(DriveContext::for($drive, $actor, $correlation), Ability::Download, $node);
            $file = $node->file()->first() ?? throw new WireException(ErrorCode::NotFound);
            $revision = $file->versions()->whereKey($payload['revision_id'] ?? $file->current_revision_id)
                ->whereIn('status', ['committed', 'superseded'])->first() ?? throw new WireException(ErrorCode::NotFound);
            $blob = $revision->blob()->first() ?? throw new WireException(ErrorCode::NotFound);
            $hold = $this->activeHold($node, $revision);
            try {
                $stream = $this->blobs->read($blob->id);
            } catch (\RuntimeException) {
                $stream = null;
            }

            return [$node, $revision, $blob, $hold, $stream];
        });

        $hash = hash_init('sha256');
        $size = -1;
        if (is_resource($stream)) {
            try {
                // Crypto stream wrapper warnings indicate invalid ciphertext or truncation.
                $size = @hash_update_stream($hash, $stream);
            } catch (\RuntimeException) {
                $size = -1;
            } finally {
                fclose($stream);
            }
        }
        $actual = hash_final($hash);
        $expected = $payload['expected_sha256'] ?? null;
        $verified = $size === $blob->size_bytes && $size === $revision->size_bytes && hash_equals($blob->sha256, $actual)
            && hash_equals($revision->sha256, $actual) && ($expected === null || hash_equals($expected, $actual))
            && $blob->isIntact() && $revision->scan_status === 'clean' && $hold !== null;

        return [
            'node_id' => (string) $node->id, 'revision_id' => (string) $revision->id, 'blob_ref' => 'vaulter:'.$blob->id,
            'verified' => $verified, 'actual_sha256' => $actual, 'expected_sha256' => $expected,
            'size_bytes' => $revision->size_bytes, 'encrypted' => $blob->encryption_key_id !== null,
            'scan_status' => self::scanStatus($revision), 'has_active_legal_hold' => $hold !== null,
            'effective_hold_until' => self::holdUntil($hold),
        ];
    }

    public function activeHold(Node $node, ?FileRevision $revision): ?object
    {
        $ancestors = $this->tree->ancestors($node)->modelKeys();
        $targets = ['drive' => [$node->drive_id], 'subtree' => [...$ancestors, $node->id], 'node' => [$node->id]];
        if ($revision !== null) {
            $targets['file'] = [$revision->file_id];
            $targets['revision'] = [$revision->id];
        }

        $db = $this->database->connection();
        $nowDb = $db->selectOne('SELECT clock_timestamp() AS now_ts')->now_ts;
        $matches = [];
        foreach ($targets as $kind => $ids) {
            if ($ids === []) {
                continue;
            }
            $base = static fn () => $db->table('att_legal_holds')
                ->where(['drive_id' => $node->drive_id, 'tenant_id' => $node->tenant_id, 'status' => 'active', 'target_kind' => $kind])
                ->whereNull('released_at')
                ->whereIn('target_id', $ids);
            $forever = $base()->whereNull('hold_until')->first(['hold_until']);
            if ($forever !== null) {
                return $forever;
            }
            $active = $base()->where('hold_until', '>', $nowDb)->orderByDesc('hold_until')->first(['hold_until']);
            if ($active !== null) {
                $matches[] = $active;
            }
        }
        usort($matches, static fn (object $a, object $b): int => strcmp((string) $b->hold_until, (string) $a->hold_until));

        return $matches[0] ?? null;
    }

    public static function holdUntil(?object $hold): ?string
    {
        return isset($hold->hold_until) ? StatutoryRetentionCalculator::timestamp(new DateTimeImmutable($hold->hold_until)) : null;
    }

    public static function scanStatus(?FileRevision $revision): ?string
    {
        $status = $revision?->scan_status;

        return $status === 'not_required' ? 'legacy_unscanned' : $status;
    }
}
