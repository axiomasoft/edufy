<?php

declare(strict_types=1);

namespace Files\Presentation\Internal;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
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
use Files\Application\Scans\ScanRecords;
use Files\Application\ScopeTenant;
use Files\Application\Uploads\CreateUpload;
use Files\Application\Uploads\UploadRejected;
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

    public function scanStatus(OperationRequest $request): HandlerResult
    {
        $id = (string) $request->payload['file_version_id'];
        $file = $this->scopes->run($request->scope['type'], $request->scope['id'], fn () => File::query()->find($id));
        if (! $file instanceof File || $file->sha256 === null) {
            throw new WireException(ErrorCode::NotFound);
        }
        if ($request->caller->service === 'government') {
            $upload = UploadIntent::query()->find($id);
            if ($request->scope['purpose'] !== 'scans.status' || $request->scope['owner'] !== 'files'
                || $upload === null || $upload->caller_service !== 'government' || $upload->purpose !== 'government.contingent_export'
                || $upload->scope_type !== $request->scope['type'] || $upload->scope_id !== $request->scope['id']) {
                throw new WireException(ErrorCode::Forbidden);
            }
        }

        return new HandlerResult(['result' => [
            'file_version_id' => $file->id,
            'scan_status' => FileWireView::scanStatus($file->scan_status),
            'sha256' => (string) $file->sha256,
        ]]);
    }

    public function prepare(OperationRequest $request): HandlerResult
    {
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
        if ($account === null || ! is_string($claimed) || $claimed !== $account) {
            return new HandlerResult(['result' => null]);
        }
        $fileId = (string) $request->payload['file_id'];

        try {
            $receipt = $this->scopes->run($request->scope['type'], $request->scope['id'], function () use ($request, $fileId, $account): DownloadReceipt {
                $file = File::query()->find($fileId);
                if (! $file instanceof File) {
                    throw new DownloadDenied('missing');
                }

                return $this->downloads->authorize(
                    file: $file,
                    callerService: $request->caller->service,
                    actorAccountId: $account,
                    principal: $request->actorCredential,
                    purpose: $request->scope['purpose'],
                    expectedRevision: $request->expectedRevision,
                    scopeType: $request->scope['type'],
                    scopeId: $request->scope['id'],
                );
            });
        } catch (DownloadDenied $e) {
            if ($e->reason === 'stale') {
                throw new WireException(ErrorCode::StaleRevision);
            }

            return new HandlerResult(['result' => null]);
        }
        $file = $this->scopes->run($request->scope['type'], $request->scope['id'], fn () => File::query()->findOrFail($fileId));

        return new HandlerResult(['result' => FileWireView::file($file->toData(), $receipt->id)]);
    }

    public function attach(OperationRequest $request): HandlerResult
    {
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
            // Lock and re-read local bindings after the remote preparation; no callback under this lock.
            $purpose = $this->scopes->run($request->scope['type'], $request->scope['id'], function () use ($request, $type): string {
                BindingLocks::acquire([(string) $request->payload['file_id']]);

                return $this->objectPurpose($request, $type);
            });
            if (! hash_equals($prepared['purpose'], $purpose)) {
                throw new WireException(ErrorCode::Forbidden);
            }
        }
    }

    private function objectPurpose(OperationRequest $request, string $type): string
    {
        if ($request->caller->service !== 'government' || $type !== 'contingent_export') {
            return $request->scope['purpose'];
        }
        if ($request->operation->id !== 'files.attach_file.attach'
            || $request->scope['type'] !== 'school' || $request->scope['owner'] !== 'files'
            || $request->scope['purpose'] !== 'attach_file.attach') {
            throw new WireException(ErrorCode::Forbidden);
        }
        $id = $request->payload['file_id'];
        $upload = UploadIntent::query()->find($id);
        $file = $this->scopes->run('school', $request->scope['id'], fn () => File::query()->find($id));
        if ($upload === null || $file === null || $upload->caller_service !== 'government'
            || $upload->scope_type !== 'school' || $upload->scope_id !== $request->scope['id']
            || $upload->purpose !== 'government.contingent_export' || $file->school_id !== $upload->scope_id
            || $file->sha256 !== $upload->sha256 || $file->size_bytes !== $upload->size_bytes
            || ! app(ScanRecords::class)->isCurrentClean($id)) {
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
            $expected = $request->payload + ['scope_type' => $request->scope['type'], 'scope_id' => $request->scope['id']];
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
}
