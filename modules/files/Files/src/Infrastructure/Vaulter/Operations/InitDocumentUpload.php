<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Operations;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Files\Domain\Retention\StatutoryRetentionCalculator;
use Files\Infrastructure\Vaulter\EdufyVaulterTenantResolver;
use Illuminate\Support\Str;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Data\Uploads\InitiateUploadInput;
use Vaulter\Drive\Enums\Uploads\UploadProtocol;
use Vaulter\Drive\Enums\Uploads\UploadStatus;
use Vaulter\Drive\Models\Uploads\UploadSession;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Uploads\StagedUpload;
use Vaulter\Drive\Uploads\TusUploadHandler;
use Vaulter\Drive\Uploads\UploadSessionManager;
use Vaulter\ValueObjects\Access\Actor;

final readonly class InitDocumentUpload
{
    public const int INLINE_LIMIT = 15_728_640;

    public const int MAX_BYTES = 524_288_000;

    public function __construct(
        private EnsureCrmVaultFolder $vault,
        private OperationGuard $access,
        private EdufyVaulterTenantResolver $tenant,
        private VaulterDatabase $database,
        private UploadSessionManager $sessions,
        private TusUploadHandler $tus,
        private StagedUpload $staged,
    ) {}

    public function execute(array $payload, string $environment, Actor $actor, string $caller, string $correlation): array
    {
        $this->vault->assertUpload($payload['drive_profile'], $payload['content_type'], $payload['total_size_bytes'], $payload['filename']);
        $drive = $this->vault->drive($payload['drive_profile'], $payload['owner_ref'], $environment, $actor);
        $this->database->lockAggregateShared('drives', $drive->id);
        $context = DriveContext::for($drive, $actor, $correlation);
        $this->access->authorizeCreate($context, $drive->rootNode()->firstOrFail());
        $session = $this->sessions->initiate($context, new InitiateUploadInput(
            protocol: UploadProtocol::Tus,
            targetName: $payload['filename'],
            expectedSha256: $payload['expected_sha256'],
            totalSizeBytes: $payload['total_size_bytes'],
            mimeType: $payload['content_type'],
            metadata: ['files_document_upload' => true, 'caller_service' => $caller],
        ));
        if (isset($payload['chunk_size_bytes'])) {
            $session->forceFill(['chunk_size' => $payload['chunk_size_bytes']])->save();
        }

        $parameters = ['stagedUploadId' => $session->upload_id, 'tenant' => $this->tenant->toDomainTenantRef(), 'environment' => $environment];

        return [
            'staged_upload_id' => $session->upload_id,
            'drive_id' => (string) $drive->id,
            'upload_chunk_url' => route('files.document-uploads.chunks', $parameters),
            'complete_url' => route('files.document-uploads.complete', $parameters),
            'expires_at' => StatutoryRetentionCalculator::timestamp(DateTimeImmutable::createFromInterface($session->expires_at)),
            'max_bytes' => self::MAX_BYTES,
        ];
    }

    public function session(string $id, string $actor, string $caller, bool $lock = false): UploadSession
    {
        $session = UploadSession::query()->where('upload_id', $id)->where('tenant_id', $this->tenant->current())
            ->when($lock, static fn ($query) => $query->lockForUpdate())->first();
        if ($session === null || (string) $session->created_by !== $actor
            || ($session->metadata['files_document_upload'] ?? false) !== true
            || ($session->metadata['caller_service'] ?? null) !== $caller) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($session->expires_at === null || $session->expires_at->isPast()) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/payload/staged_upload_id', 'reason' => 'files.staged_upload_expired']]);
        }

        return $session;
    }

    public function transfer(string $id, string $environment, Actor $actor, string $caller, mixed $bytes, ?int $offset): array
    {
        return $this->database->transaction(function () use ($id, $environment, $actor, $caller, $bytes, $offset): array {
            $preview = $this->session($id, (string) $actor->ref()->id, $caller);
            $drive = $this->vault->find((string) $preview->drive_id, $environment);
            $this->database->lockAggregateShared('drives', $drive->id);
            $context = DriveContext::for($drive, $actor, (string) Str::ulid());
            $this->access->authorizeCreate($context, $drive->rootNode()->firstOrFail());
            $session = $this->session($id, (string) $actor->ref()->id, $caller, lock: true);
            if ($offset !== null) {
                return $this->tus->patch($session, $bytes, $offset);
            }

            if (! in_array($session->status, [UploadStatus::Uploading, UploadStatus::Assembled], true)
                || $session->received_bytes !== $session->total_size_bytes
                || $this->staged->size($session) !== $session->total_size_bytes) {
                throw new WireException(ErrorCode::Invalid, [['reason' => 'files.staged_upload_incomplete']]);
            }
            $this->sessions->markAssembled($session);

            return ['staged_upload_id' => $id, 'status' => 'assembled'];
        }, attempts: 1);
    }
}
