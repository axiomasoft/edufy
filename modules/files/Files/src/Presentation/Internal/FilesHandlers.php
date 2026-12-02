<?php

declare(strict_types=1);

namespace Files\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\InputFingerprint;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Files\Application\ArchiveAttachments;
use Files\Application\AttachFile;
use Files\Application\Binding\BindingLocks;
use Files\Application\Downloads\DownloadAuthorization;
use Files\Application\Downloads\DownloadDenied;
use Files\Application\Permissions\CanonicalActor;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\Prepare\PrepareAttachments;
use Files\Application\Prepare\PrepareRejected;
use Files\Application\ReplaceAttachments;
use Files\Application\ScopeTenant;
use Files\Application\Uploads\CreateUpload;
use Files\Application\Uploads\UploadRejected;
use Files\Contracts\FileData;
use Files\Domain\Models\DownloadReceipt;
use Files\Domain\Models\File;
use Files\Domain\Models\PreparedAttachment;
use Files\Domain\Models\UploadIntent;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;
use WeakMap;

/** Owner handlers for the files v1 contract. No foreign module class is referenced. */
final readonly class FilesHandlers
{
    /** Same school-id shape ScopeTenant accepts. A non-uuid school id must not fall through to platform rows. */
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    /** @var WeakMap<OperationRequest, array{account: ?string, mutation: bool, purpose: string}> Ephemeral, exact immutable request keys. */
    private WeakMap $commands;

    public function __construct(
        private CreateUpload $uploads,
        private ScopeTenant $scopes,
        private AttachFile $attach,
        private ReplaceAttachments $replace,
        private ArchiveAttachments $archive,
        private PrepareAttachments $prepare,
        private DownloadAuthorization $downloads,
        private CanonicalActor $actors,
        private ObjectPermission $permission,
    ) {
        $this->commands = new WeakMap;
    }

    /** Current result access, with no upload, attachment or receipt mutation. */
    public function authorizeCommand(OperationRequest $request): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Current command authority must be prepared outside SQL locks.');
        }
        if ($this->refusesSchoolScope($request)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($request->operation->id === 'files.uploads.create') {
            if ($request->caller->service === 'government' && ($request->scope['type'] !== 'school' || $request->scope['owner'] !== 'files'
                || $request->scope['purpose'] !== 'uploads.create' || $request->payload['purpose'] !== 'government.contingent_export')) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $this->commands[$request] = ['account' => null, 'mutation' => true, 'purpose' => 'uploads.create'];
            $this->guardHistoricalReceipt($request, null);

            // Upload admission is an existing service operation; no end-user identity is inferred.
            return 'service:'.$request->caller->service;
        }
        $account = $this->actors->accountId($request->actorCredential);
        if ($account === null) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $prepared = $request->operation->id === 'files.attachments.prepare';
        $type = (string) $request->payload[$prepared ? 'target_type' : 'attachable_type'];
        $id = (string) $request->payload[$prepared ? 'target_id' : 'attachable_id'];
        $purpose = $this->objectPurpose($request, $type);
        if (! $this->permission->allows(
            ownerService: $request->caller->service, objectType: $type, objectId: $id,
            accountId: $account, scopeId: $request->scope['id'], purpose: $purpose,
            // Result access uses current authority; the original expected revision remains in the input hash.
            expectedRevision: null,
        )) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $this->guardHistoricalReceipt($request, $account);
        $mutation = $request->expectedRevision === null || $this->permission->allows(
            ownerService: $request->caller->service, objectType: $type, objectId: $id,
            accountId: $account, scopeId: $request->scope['id'], purpose: $purpose,
            expectedRevision: $request->expectedRevision,
        );
        $this->commands[$request] = ['account' => $account, 'mutation' => $mutation, 'purpose' => $purpose];

        return 'actor:'.$account;
    }

    public function createUpload(OperationRequest $request): HandlerResult
    {
        if (! isset($this->commands[$request])) {
            throw new WireException(ErrorCode::Forbidden);
        }
        try {
            $upload = $this->uploads->reserve(
                callerService: $request->caller->service,
                purpose: (string) $request->payload['purpose'],
                contentType: (string) $request->payload['content_type'],
                sizeBytes: (int) $request->payload['size_bytes'],
                sha256: (string) $request->payload['sha256'],
                scopeType: $request->scope['type'],
                scopeId: $request->scope['id'],
                operationId: $request->operationId,
            );
        } catch (UploadRejected $error) {
            throw new WireException($error->reason === 'idempotency_conflict' ? ErrorCode::IdempotencyConflict : ErrorCode::Invalid);
        }

        return new HandlerResult(['result' => [
            'upload_id' => $upload->id,
            'expires_at' => FileWireView::date($upload->expires_at),
        ]]);
    }

    public function prepare(OperationRequest $request): HandlerResult
    {
        if ($this->refusesSchoolScope($request)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $this->guardObject($request, (string) $request->payload['target_type'], (string) $request->payload['target_id']);
        $account = $this->commands[$request]['account'];
        /** @var list<string> $ids */
        $ids = array_values($request->payload['file_version_ids']);
        try {
            $prepared = $this->prepare->store(
                operationId: $request->operationId,
                callerService: $request->caller->service,
                objectType: (string) $request->payload['target_type'],
                objectId: (string) $request->payload['target_id'],
                actorAccountId: $account,
                fileVersionIds: $ids,
                expectedObjectRevision: $request->expectedRevision,
                purpose: $request->scope['purpose'],
                scopeType: $request->scope['type'],
                scopeId: $request->scope['id'],
                statusInputHash: $request->fingerprint?->legacyV0 ?? InputFingerprint::legacyHash($request->operation->id,
                    ['scope' => $request->scope, 'payload' => $request->payload, 'expected_revision' => $request->expectedRevision]),
            );
        } catch (PrepareRejected $e) {
            throw new WireException(match ($e->reason) {
                'missing_version' => ErrorCode::NotFound,
                'idempotency_conflict' => ErrorCode::IdempotencyConflict,
                default => ErrorCode::Forbidden,
            });
        }

        return new HandlerResult(['result' => [
            'prepared_operation_id' => $prepared->operation_id,
            'expires_at' => FileWireView::date($prepared->expires_at),
        ]]);
    }

    public function authorizeDownload(OperationRequest $request): HandlerResult
    {
        $account = $this->actors->accountId($request->actorCredential);
        $claimed = $request->payload['actor_id'] ?? null;
        $fileId = $request->payload['file_id'] ?? null;
        if ($account === null || ! is_string($claimed) || $claimed !== $account
            || ! is_string($fileId) || preg_match(self::UUID, $fileId) !== 1 || $this->refusesSchoolScope($request)) {
            return new HandlerResult(['result' => null]);
        }

        try {
            /** @var array{0: DownloadReceipt, 1: FileData} $loaded */
            $loaded = $this->scopes->run($request->scope['type'], $request->scope['id'], function () use ($request, $fileId, $account): array {
                $file = File::query()->whereKey($fileId)->first();
                if (! $file instanceof File || ($request->scope['type'] === 'school' && ! $this->sameUuid($file->school_id, $request->scope['id']))) {
                    throw new DownloadDenied('missing');
                }
                $receipt = $this->downloads->authorize(
                    file: $file,
                    callerService: $request->caller->service,
                    actorAccountId: $account,
                    principal: $request->actorCredential,
                    purpose: $request->scope['purpose'],
                    expectedRevision: $request->expectedRevision,
                    scopeType: $request->scope['type'],
                    scopeId: $request->scope['id'],
                );

                return [$receipt, $file->toData()];
            });
        } catch (DownloadDenied $e) {
            if ($e->reason === 'stale') {
                throw new WireException(ErrorCode::StaleRevision);
            }

            return new HandlerResult(['result' => null]);
        }

        return new HandlerResult(['result' => FileWireView::file($loaded[1], $loaded[0]->id)]);
    }

    public function attach(OperationRequest $request): HandlerResult
    {
        if ($this->refusesSchoolScope($request)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $this->guardObject($request, (string) $request->payload['attachable_type'], (string) $request->payload['attachable_id']);
        try {
            $data = $this->scopes->run($request->scope['type'], $request->scope['id'], fn () => $this->attach->attachFor(
                fileId: (string) $request->payload['file_id'],
                attachableType: (string) $request->payload['attachable_type'],
                attachableId: (string) $request->payload['attachable_id'],
                ownerService: $request->caller->service,
                purpose: $request->scope['purpose'],
                expectedRevision: $request->expectedRevision,
            ));
        } catch (LogicException) {
            throw new WireException(ErrorCode::Invalid);
        } catch (ModelNotFoundException) {
            throw new WireException(ErrorCode::NotFound);
        }

        return new HandlerResult(['result' => FileWireView::file($data, $data->id)]);
    }

    public function replace(OperationRequest $request): HandlerResult
    {
        if ($this->refusesSchoolScope($request)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $this->guardObject($request, (string) $request->payload['attachable_type'], (string) $request->payload['attachable_id']);
        try {
            $this->scopes->run($request->scope['type'], $request->scope['id'], function () use ($request): void {
                $this->replace->replace(
                    attachableType: (string) $request->payload['attachable_type'],
                    attachableId: (string) $request->payload['attachable_id'],
                    fileIds: is_array($request->payload['file_ids']) ? $request->payload['file_ids'] : [],
                    ownerService: $request->caller->service,
                    purpose: $request->scope['purpose'],
                    expectedRevision: $request->expectedRevision,
                );
            });
        } catch (LogicException) {
            throw new WireException(ErrorCode::Invalid);
        }

        return new HandlerResult([]);
    }

    public function archive(OperationRequest $request): HandlerResult
    {
        if ($this->refusesSchoolScope($request)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $this->guardObject($request, (string) $request->payload['attachable_type'], (string) $request->payload['attachable_id']);
        $this->scopes->run($request->scope['type'], $request->scope['id'], function () use ($request): void {
            $this->archive->archive(
                attachableType: (string) $request->payload['attachable_type'],
                attachableId: (string) $request->payload['attachable_id'],
            );
        });

        return new HandlerResult([]);
    }

    public function archiveFileIfArchived(OperationRequest $request): HandlerResult
    {
        if ($this->refusesSchoolScope($request)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $this->guardObject($request, (string) $request->payload['attachable_type'], (string) $request->payload['attachable_id']);
        $held = $this->scopes->run($request->scope['type'], $request->scope['id'], fn (): bool => $this->archive->archiveFileIfArchived(
            attachableType: (string) $request->payload['attachable_type'],
            attachableId: (string) $request->payload['attachable_id'],
            fileId: (string) $request->payload['file_id'],
        ));

        return new HandlerResult(['result' => $held]);
    }

    public function releaseExpired(OperationRequest $request): HandlerResult
    {
        if ($this->refusesSchoolScope($request)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $this->guardObject($request, (string) $request->payload['attachable_type'], (string) $request->payload['attachable_id']);
        try {
            $released = $this->scopes->run($request->scope['type'], $request->scope['id'], fn (): bool => $this->archive->releaseExpired(
                attachableType: (string) $request->payload['attachable_type'],
                attachableId: (string) $request->payload['attachable_id'],
            ));
        } catch (LogicException) {
            throw new WireException(ErrorCode::Conflict);
        }

        return new HandlerResult(['result' => $released]);
    }

    public function hasAttachment(OperationRequest $request): HandlerResult
    {
        if ($this->refusesSchoolScope($request)) {
            return new HandlerResult(['result' => false]);
        }
        $type = (string) $request->payload['attachable_type'];
        $id = (string) $request->payload['attachable_id'];
        if (! $this->permission->allows(
            ownerService: $request->caller->service,
            objectType: $type,
            objectId: $id,
            accountId: $this->actors->accountId($request->actorCredential),
            scopeId: is_string($request->scope['id'] ?? null) ? $request->scope['id'] : null,
            purpose: $request->scope['purpose'],
            expectedRevision: $request->expectedRevision,
        )) {
            return new HandlerResult(['result' => false]);
        }
        $exists = $this->scopes->run($request->scope['type'], $request->scope['id'], fn (): bool => $this->attach->hasAttachment(
            attachableType: $type,
            attachableId: $id,
        ));

        return new HandlerResult(['result' => $exists]);
    }

    private function guardObject(OperationRequest $request, string $type, string $id): void
    {
        $prepared = $this->commands[$request] ?? null;
        if ($prepared === null || ! $prepared['mutation'] || $prepared['account'] === null) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($request->caller->service === 'government' && $type === 'contingent_export') {
            $fileId = $request->payload['file_id'] ?? null;
            if (! is_string($fileId) || preg_match(self::UUID, $fileId) !== 1 || $this->refusesSchoolScope($request)) {
                throw new WireException(ErrorCode::Forbidden);
            }
            // Lock and re-read local bindings after the remote preparation; no callback under this lock.
            $purpose = $this->scopes->run($request->scope['type'], $request->scope['id'], function () use ($request, $type, $fileId): string {
                BindingLocks::acquire([$fileId]);

                return $this->objectPurpose($request, $type);
            });
            if (! hash_equals($prepared['purpose'], $purpose)) {
                throw new WireException(ErrorCode::Forbidden);
            }
        }
    }

    private function objectPurpose(OperationRequest $request, string $type): string
    {
        if ($request->caller->service === 'school' && $type === ObjectPermission::CLUB_VERIFICATION && str_starts_with($request->operation->id, 'files.')) {
            // The owner separates view from attach by purpose. A command is always asked as its own operation, so a
            // caller label cannot turn a mutation into a view (a reviewer's view right never carries to attach).
            return substr($request->operation->id, strlen('files.'));
        }
        if ($request->caller->service !== 'government' || $type !== 'contingent_export') {
            return $request->scope['purpose'];
        }
        if ($request->operation->id !== 'files.attach_file.attach'
            || $request->scope['type'] !== 'school' || $request->scope['owner'] !== 'files'
            || $request->scope['purpose'] !== 'attach_file.attach') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $id = $request->payload['file_id'] ?? null;
        $scopeId = $request->scope['id'] ?? null;
        if (! is_string($id) || preg_match(self::UUID, $id) !== 1 || ! is_string($scopeId) || preg_match(self::UUID, $scopeId) !== 1) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $upload = UploadIntent::query()->whereKey($id)
            ->where('caller_service', 'government')
            ->where('scope_type', 'school')
            ->where('scope_id', $scopeId)
            ->where('purpose', 'government.contingent_export')
            ->first();
        $file = $this->scopes->run('school', $scopeId, fn () => File::query()->whereKey($id)->first());
        if (! $upload instanceof UploadIntent || ! $file instanceof File || $upload->caller_service !== 'government'
            || $upload->scope_type !== 'school' || $upload->scope_id !== $scopeId
            || $upload->purpose !== 'government.contingent_export' || $file->school_id !== $upload->scope_id
            || $file->sha256 !== $upload->sha256 || $file->size_bytes !== $upload->size_bytes) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return 'attach_file.attach.file_'.str_replace('-', '', $id).'.sha256_'.$file->sha256;
    }

    /** A conflict with pre-registry custody must not become the first durable outcome and poison a valid old retry. */
    private function guardHistoricalReceipt(OperationRequest $request, ?string $account): void
    {
        if ($request->operation->id === 'files.uploads.create') {
            $receipt = UploadIntent::query()->where('caller_service', $request->caller->service)->where('operation_id', $request->operationId)->first()
                ?? UploadIntent::query()->whereKey($request->operationId)->where('caller_service', $request->caller->service)->whereNull('operation_id')->first();
            // Envelope scope wins. A payload key must not retarget another school's receipt.
            $expected = [
                'purpose' => $request->payload['purpose'] ?? null,
                'content_type' => $request->payload['content_type'] ?? null,
                'size_bytes' => $request->payload['size_bytes'] ?? null,
                'sha256' => $request->payload['sha256'] ?? null,
                'scope_type' => $request->scope['type'],
                'scope_id' => $request->scope['id'],
            ];
        } elseif ($request->operation->id === 'files.attachments.prepare') {
            $receipt = PreparedAttachment::query()->where('caller_service', $request->caller->service)->where('operation_id', $request->operationId)->first();
            if ($receipt !== null && $receipt->actor_account_id !== $account) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $expected = [
                'object_type' => $request->payload['target_type'], 'object_id' => $request->payload['target_id'],
                'expected_object_revision' => $request->expectedRevision, 'purpose' => $request->scope['purpose'],
                'scope_type' => $request->scope['type'], 'scope_id' => $request->scope['id'],
            ];
            if ($receipt !== null && $receipt->files()->orderBy('position')->pluck('file_version_id')->all() !== array_values($request->payload['file_version_ids'])) {
                throw new WireException(ErrorCode::IdempotencyConflict);
            }
        } else {
            return;
        }
        if ($receipt !== null) {
            foreach ($expected as $field => $value) {
                if ($receipt->{$field} !== $value) {
                    throw new WireException(ErrorCode::IdempotencyConflict);
                }
            }
        }
    }

    /** School scope with a non-uuid id is not platform. ScopeTenant would otherwise read school_id null rows. */
    private function refusesSchoolScope(OperationRequest $request): bool
    {
        if (($request->scope['type'] ?? null) !== 'school') {
            return false;
        }
        $id = $request->scope['id'] ?? null;

        return ! is_string($id) || preg_match(self::UUID, $id) !== 1;
    }

    private function sameUuid(mixed $left, mixed $right): bool
    {
        return is_string($left) && is_string($right) && strtolower($left) === strtolower($right);
    }
}
