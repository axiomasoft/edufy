<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Operations;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use RuntimeException;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Enums\Uploads\UploadStatus;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Profiles\ProfilePolicy;
use Vaulter\Drive\Profiles\ProfileRegistry;
use Vaulter\Drive\Uploads\StagedUpload;
use Vaulter\Media\Content\ScanInput;
use Vaulter\Media\Content\ScanResult;
use Vaulter\Media\Contracts\Cas\BlobStore;
use Vaulter\Media\Contracts\Cas\ContentScanner;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Contracts\Cas\StagedObject;
use Vaulter\Media\Enums\Cas\ScanVerdict;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\ValueObjects\Access\Actor;

final readonly class PrepareImmutableDocumentUpload
{
    public function __construct(
        private VaulterDatabase $database,
        private EdufyVaulterTenantResolver $tenant,
        private EnsureCrmVaultFolder $vault,
        private OperationGuard $access,
        private InitDocumentUpload $uploads,
        private StagedUpload $stagedUploads,
        private ContentStore $content,
        private ContentScanner $scanner,
        private BlobStore $blobs,
        private ProfileRegistry $profiles,
        private ProfilePolicy $policy,
    ) {}

    public function execute(array $payload, string $owner, string $environment, Actor $actor, string $caller, string $operationId, string $correlation): array
    {
        if ($this->database->connection()->transactionLevel() !== 0) {
            throw new WireException(ErrorCode::Unavailable);
        }
        [$drive, $session] = $this->database->transaction(function () use ($payload, $owner, $environment, $actor, $caller, $correlation): array {
            $drive = $this->vault->drive($payload['drive_profile'], $owner, $environment);
            if ($drive !== null) {
                $this->access->authorizeCreate(DriveContext::for($drive, $actor, $correlation), $drive->rootNode()->firstOrFail());
            }
            if (! isset($payload['staged_upload_id'])) {
                return [$drive, null];
            }
            $session = $this->uploads->session($payload['staged_upload_id'], (string) $actor->ref()->id, $caller);
            if ($drive === null || (string) $session->drive_id !== (string) $drive->id
                || $session->target_name !== $payload['filename'] || $session->mime_type !== $payload['content_type']) {
                throw new WireException(ErrorCode::Forbidden);
            }
            if (! in_array($session->status, [UploadStatus::Assembled, UploadStatus::Committed], true)
                || $session->total_size_bytes <= InitDocumentUpload::INLINE_LIMIT
                || $session->total_size_bytes > InitDocumentUpload::MAX_BYTES
                || $session->total_size_bytes !== $session->received_bytes) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/staged_upload_id', 'reason' => 'files.staged_upload_incomplete']]);
            }
            if ($session->result_node_id !== null) {
                // A concurrent commit of this same operation will be replayed under the Wire lock.
                throw new WireException(ErrorCode::Conflict, [['reason' => 'files.staged_upload_consumed']]);
            }

            // StagedUpload resolves the storage disk after leaving this tenant transaction.
            $session->setRelation('storage', $drive);

            return [$drive, $session];
        });

        $stream = $session === null ? $this->inline($payload['content_base64'])
            : ($session->assembled_blob_id === null ? $this->stagedUploads->readStream($session)
                : $this->database->transaction(fn () => $this->blobs->read($session->assembled_blob_id)));
        if (! is_resource($stream)) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/staged_upload_id', 'reason' => 'files.staged_upload_missing']]);
        }

        $staged = null;
        try {
            try {
                $staged = $this->content->stage($stream);
            } finally {
                fclose($stream);
            }
            $size = $staged->sizeBytes();
            $digest = $staged->sha256();
            if (($session !== null && $size !== $session->total_size_bytes) || ! hash_equals($payload['expected_sha256'], $digest)
                || ($session !== null && ! hash_equals($session->expected_sha256 ?? '', $digest))) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/expected_sha256', 'reason' => 'sha256_mismatch']]);
            }
            $this->vault->assertUpload($payload['drive_profile'], $payload['content_type'], $size, $payload['filename']);
            $tenant = $this->tenant->toVaulterHostUuid();
            $scope = BlobScope::tenant($tenant);
            $profile = $this->profiles->get($payload['drive_profile']);
            $scan = $this->scan($staged, $scope, $tenant, $drive->id ?? 'document-vault', $operationId,
                $payload['content_type'], $this->policy->scanSpecs($profile)[0]->policyVersion);

            return ['blob' => $this->blobs->commitStaged($staged, $scope, $profile->getDisk()),
                'scan' => $scan, 'scanner_key' => $this->scanner->key(), 'scanner_version' => $this->scanner->version(), 'session' => $session];
        } finally {
            $staged?->discard();
        }
    }

    private function inline(string $encoded): mixed
    {
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || strlen($bytes) > InitDocumentUpload::INLINE_LIMIT) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/content_base64', 'reason' => 'files.invalid_inline_bytes']]);
        }
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false || fwrite($stream, $bytes) !== strlen($bytes) || ! rewind($stream)) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            throw new WireException(ErrorCode::Unavailable);
        }

        return $stream;
    }

    private function scan(StagedObject $staged, BlobScope $scope, string $tenant, string $drive,
        string $operation, string $mime, string $policyVersion): ScanResult
    {
        $stream = $staged->readStream();
        try {
            $result = $this->scanner->scan(new ScanInput(
                stream: $stream, revisionId: $operation, blobId: $staged->sha256(), driveId: $drive,
                tenantId: $tenant, scopeKey: $scope->key(), sha256: $staged->sha256(), size: $staged->sizeBytes(),
                detectedMime: $mime, scannerVersion: $this->scanner->version(), policyVersion: $policyVersion,
                deadline: new DateTimeImmutable('+60 seconds'),
            ));
        } catch (RuntimeException) {
            throw new WireException(ErrorCode::Unavailable, [['reason' => 'file_scanner_unavailable']]);
        } finally {
            fclose($stream);
        }
        if ($result->verdict === ScanVerdict::Infected) {
            throw new WireException(ErrorCode::Invalid, [['reason' => 'virus_detected']]);
        }
        if ($result->verdict !== ScanVerdict::Clean) {
            throw new WireException(ErrorCode::Unavailable, [['reason' => 'file_scanner_unavailable']]);
        }

        return $result;
    }
}
