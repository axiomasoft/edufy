<?php

declare(strict_types=1);

namespace Files\Application\Prepare;

use Carbon\CarbonImmutable;
use Files\Application\Downloads\DownloadDenied;
use Files\Application\Downloads\ServeReceipt;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\ScopeTenant;
use Files\Domain\Models\File;
use Files\Domain\Models\PreparedAttachment;
use Files\Domain\Models\PreparedAttachmentFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores a bounded exact set. Does not consume or bind it (K2 commits the binding).
 * Expected version number is captured from each immutable version at prepare time.
 */
final readonly class PrepareAttachments
{
    public function __construct(
        private ObjectPermission $permission,
        private ScopeTenant $scopes,
    ) {}

    /** @param list<string> $fileVersionIds */
    public function execute(
        string $operationId,
        string $callerService,
        string $objectType,
        string $objectId,
        string $actorAccountId,
        array $fileVersionIds,
        ?int $expectedObjectRevision,
        string $purpose,
        ?string $principal,
        string $scopeType,
        ?string $scopeId,
    ): PreparedAttachment {
        if (! $this->permission->allows(
            ownerService: $callerService,
            objectType: $objectType,
            objectId: $objectId,
            accountId: $actorAccountId,
            scopeId: $scopeId,
            purpose: $purpose,
            expectedRevision: $expectedObjectRevision,
        )) {
            throw new PrepareRejected('denied');
        }

        return $this->store($operationId, $callerService, $objectType, $objectId, $actorAccountId, $fileVersionIds, $expectedObjectRevision, $purpose, $scopeType, $scopeId);
    }

    /**
     * Local SQL phase after the exact wire request has current actor/object authority. No remote reads here.
     *
     * @param  list<string>  $fileVersionIds
     */
    public function store(string $operationId, string $callerService, string $objectType, string $objectId, string $actorAccountId, array $fileVersionIds, ?int $expectedObjectRevision, string $purpose, string $scopeType, ?string $scopeId, ?string $statusInputHash = null): PreparedAttachment
    {
        if (count($fileVersionIds) > 100) {
            throw new PrepareRejected('bounded');
        }
        if (count($fileVersionIds) !== count(array_unique($fileVersionIds))) {
            throw new PrepareRejected('duplicate');
        }

        return $this->scopes->run($scopeType, $scopeId, function () use ($operationId, $callerService, $objectType, $objectId, $actorAccountId, $fileVersionIds, $expectedObjectRevision, $purpose, $scopeType, $scopeId, $statusInputHash): PreparedAttachment {
            return DB::transaction(function () use ($operationId, $callerService, $objectType, $objectId, $actorAccountId, $fileVersionIds, $expectedObjectRevision, $purpose, $scopeType, $scopeId, $statusInputHash): PreparedAttachment {
                $existing = PreparedAttachment::query()->where('caller_service', $callerService)->where('operation_id', $operationId)->first();
                if ($existing instanceof PreparedAttachment) {
                    if ($existing->caller_service !== $callerService || $existing->actor_account_id !== $actorAccountId
                        || $existing->object_type !== $objectType || $existing->object_id !== $objectId
                        || $existing->purpose !== $purpose || $existing->scope_type !== $scopeType || $existing->scope_id !== $scopeId) {
                        throw new PrepareRejected('denied');
                    }
                    // Pre-registry prepares also retain their exact input. They must not seed a new command outcome
                    // for a changed set or revision after an upgrade or a lost historical response.
                    if ($existing->expected_object_revision !== $expectedObjectRevision
                        || $existing->files()->orderBy('position')->pluck('file_version_id')->all() !== array_values($fileVersionIds)) {
                        throw new PrepareRejected('idempotency_conflict');
                    }

                    if ($existing->status_input_hash === null && $statusInputHash !== null) {
                        $existing->forceFill(['status_input_hash' => $statusInputHash])->save();
                    }

                    $this->versions($fileVersionIds, $scopeType, $scopeId);

                    return $existing;
                }
                $orderedIds = array_values($fileVersionIds);
                $files = $this->versions($orderedIds, $scopeType, $scopeId);
                $rows = [];
                foreach ($orderedIds as $position => $fileVersionId) {
                    $file = $files->get(strtolower((string) $fileVersionId));
                    $rows[] = [
                        'id' => (string) Str::uuid7(),
                        'file_version_id' => $file->id,
                        'expected_version_number' => (int) $file->version_number,
                        'position' => $position,
                    ];
                }
                $prepared = new PreparedAttachment;
                $prepared->forceFill([
                    'id' => (string) Str::uuid7(),
                    'operation_id' => $operationId,
                    'caller_service' => $callerService,
                    'object_type' => $objectType,
                    'object_id' => $objectId,
                    'actor_account_id' => $actorAccountId,
                    'purpose' => $purpose,
                    'expected_object_revision' => $expectedObjectRevision,
                    'scope_type' => $scopeType,
                    'scope_id' => $scopeId,
                    'status_input_hash' => $statusInputHash,
                    'expires_at' => CarbonImmutable::now('UTC')->addMinutes(15),
                ])->save();
                foreach ($rows as $row) {
                    $line = new PreparedAttachmentFile;
                    $line->forceFill($row + ['prepared_id' => $prepared->id])->save();
                }

                return $prepared;
            });
        });
    }

    /** @param list<string> $ids */
    private function versions(array $ids, string $scopeType, ?string $scopeId): Collection
    {
        $files = File::query()->whereIn('id', $ids)->orderBy('id')->sharedLock()->get()->keyBy('id');
        if ($files->count() !== count($ids)) {
            throw new PrepareRejected('missing_version');
        }
        foreach ($files as $file) {
            if ($file->sha256 === null) {
                throw new PrepareRejected('missing_version');
            }
            try {
                ServeReceipt::requireClean($file, $scopeType, $scopeId);
            } catch (DownloadDenied $error) {
                throw new PrepareRejected($error->reason);
            }
        }

        return $files;
    }
}
