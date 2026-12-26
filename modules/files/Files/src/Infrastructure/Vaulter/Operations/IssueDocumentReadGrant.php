<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Operations;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Files\Domain\Retention\StatutoryRetentionCalculator;
use Files\Infrastructure\Vaulter\EncryptedDocumentStreamGrantService;
use Illuminate\Support\Str;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Configuration\DriveOptions;
use Vaulter\Drive\Content\ContentDelivery;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\ValueObjects\Access\Actor;

final readonly class IssueDocumentReadGrant
{
    public function __construct(
        private VaulterDatabase $database,
        private EnsureCrmVaultFolder $vault,
        private EncryptedDocumentStreamGrantService $grants,
        private DriveOptions $options,
        private ContentDelivery $delivery,
    ) {}

    public function execute(array $payload, string $environment, Actor $actor, string $caller, string $correlation, bool $commerceAsset = false): array
    {
        return $this->database->transaction(function () use ($payload, $environment, $actor, $caller, $correlation, $commerceAsset): array {
            if ($payload['actor_id'] !== $actor->ref()->id) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $node = Node::query()->whereKey($payload['node_id'])->whereNull('trashed_at')->first()
                ?? throw new WireException(ErrorCode::Forbidden);
            $drive = $this->vault->find((string) $node->drive_id, $environment);
            if ($commerceAsset && $drive->profile !== 'school-materials') {
                throw new WireException(ErrorCode::Forbidden);
            }
            $revision = $node->file()->first()?->versions()->whereKey($payload['revision_id'])->first();
            if ($revision === null || $revision->scan_status !== 'clean' || $payload['blob_ref'] !== 'vaulter:'.$revision->blob_id) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $context = DriveContext::for($drive, $actor, $correlation);
            $blob = $revision->blob()->firstOrFail();
            $content = [
                'node_id' => (string) $node->id, 'revision_id' => (string) $revision->id,
                'blob_ref' => $payload['blob_ref'], 'sha256' => $revision->sha256,
                'content_type' => $revision->mime_type ?? 'application/octet-stream', 'size_bytes' => $revision->size_bytes,
                'encrypted' => $blob->encryption_key_id !== null,
            ];
            if ($this->options->downloads->deliveryMode === 'direct_signed' && $drive->profile === 'school-materials'
                && $blob->encryption_key_id === null && $blob->disk === 'school_public_cas') {
                $signed = $this->delivery->directUrl($context, $node, $revision, $payload['ttl_seconds']);

                return [
                    'grant_id' => (string) Str::uuid7(), 'delivery_mode' => 'direct_signed', 'stream_url' => $signed->url,
                    'expires_at' => StatutoryRetentionCalculator::timestamp($signed->expiresAt),
                ] + $content;
            }
            // Commerce attests the order. Files still checks the exact asset tuple and current Vaulter download ACL.
            $purpose = $commerceAsset ? 'order:'.$payload['order_id'] : $payload['purpose'];
            if (strlen($purpose) > 64) {
                $purpose = 'sha256:'.substr(hash('sha256', $purpose), 0, 57);
            }
            $grant = $this->grants->issue($context, $node, $revision, $payload['actor_id'], $caller,
                $payload['ttl_seconds'], $purpose);
            $token = basename($grant['stream_url']);
            $row = $this->database->connection()->table('att_document_stream_grants')
                ->where(['tenant_id' => $drive->tenant_id, 'token_hash' => hash('sha256', $token)])->first(['id', 'mime_type']);

            return [
                'grant_id' => $row->id, 'delivery_mode' => 'stream_grant',
                'stream_url' => route($commerceAsset ? 'files.commerce-assets.stream' : 'files.document-vault.stream',
                    ['grantToken' => $token, 'disposition' => ($payload['disposition'] ?? null) === 'attachment' ? 'attachment' : null]),
                'expires_at' => $grant['expires_at'], 'content_type' => $row->mime_type,
            ] + $content;
        });
    }
}
