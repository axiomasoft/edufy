<?php

declare(strict_types=1);

namespace Files\Application\Prepare;

use Carbon\CarbonImmutable;
use Files\Application\Permissions\ObjectPermission;
use Files\Application\ScopeTenant;
use Files\Domain\Models\File;
use Files\Domain\Models\PreparedAttachment;
use Files\Domain\Models\PreparedAttachmentFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores a bounded exact set. Does not consume or bind it (K2 is B3.2).
 * Expected scan revision is the current revision of each version at prepare time.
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
        if (count($fileVersionIds) > 100) {
            throw new PrepareRejected('bounded');
        }
        if (count($fileVersionIds) !== count(array_unique($fileVersionIds))) {
            throw new PrepareRejected('duplicate');
        }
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

        return $this->scopes->run($scopeType, $scopeId, function () use ($operationId, $callerService, $objectType, $objectId, $actorAccountId, $fileVersionIds, $expectedObjectRevision, $purpose, $scopeType, $scopeId): PreparedAttachment {
            return DB::transaction(function () use ($operationId, $callerService, $objectType, $objectId, $actorAccountId, $fileVersionIds, $expectedObjectRevision, $purpose, $scopeType, $scopeId): PreparedAttachment {
                $existing = PreparedAttachment::query()->where('operation_id', $operationId)->first();
                if ($existing instanceof PreparedAttachment) {
                    if ($existing->caller_service !== $callerService || $existing->actor_account_id !== $actorAccountId
                        || $existing->object_type !== $objectType || $existing->object_id !== $objectId
                        || $existing->purpose !== $purpose || $existing->scope_type !== $scopeType || $existing->scope_id !== $scopeId) {
                        throw new PrepareRejected('denied');
                    }

                    return $existing;
                }
                $rows = [];
                foreach (array_values($fileVersionIds) as $position => $fileVersionId) {
                    $file = File::query()->find($fileVersionId);
                    if (! $file instanceof File || $file->sha256 === null) {
                        throw new PrepareRejected('missing_version');
                    }
                    $rows[] = [
                        'id' => (string) Str::uuid7(),
                        'file_version_id' => $file->id,
                        'expected_version_number' => (int) $file->version_number,
                        'expected_scan_revision' => (int) $file->scan_revision,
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
}
