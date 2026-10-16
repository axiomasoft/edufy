<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Application\Binding\BindingLocks;
use Files\Application\Scans\ScanRecords;
use Files\Contracts\ArchiveAttachments as ArchiveAttachmentsContract;
use Files\Contracts\AttachFile as AttachFileContract;
use Files\Contracts\FileData;
use Files\Contracts\HasAttachment as HasAttachmentContract;
use Files\Domain\Models\File;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class AttachFile implements AttachFileContract, HasAttachmentContract
{
    public function __construct(private ArchiveAttachmentsContract $archives) {}

    public function attach(string $fileId, string $attachableType, string $attachableId): FileData
    {
        return $this->attachFor(
            fileId: $fileId,
            attachableType: $attachableType,
            attachableId: $attachableId,
            ownerService: null,
            purpose: null,
            expectedRevision: null,
        );
    }

    public function attachFor(string $fileId, string $attachableType, string $attachableId, ?string $ownerService, ?string $purpose, ?int $expectedRevision): FileData
    {
        return DB::transaction(function () use ($fileId, $attachableType, $attachableId, $ownerService, $purpose, $expectedRevision): FileData {
            if ($ownerService === 'government' && $attachableType === 'contingent_export') {
                BindingLocks::acquire([$fileId]);
                if (! app(ScanRecords::class)->isCurrentClean($fileId)) {
                    throw new LogicException('Export binding requires a current clean verdict.');
                }
            }
            if (LocalAttachable::is($attachableType)) {
                $this->archives->archiveFileIfArchived(
                    attachableType: $attachableType,
                    attachableId: $attachableId,
                    fileId: $fileId,
                );
            }

            $file = File::query()->lockForUpdate()->findOrFail($fileId);

            if ($file->attachable_type !== null && ($file->attachable_type !== $attachableType || $file->attachable_id !== $attachableId)) {
                throw new LogicException('Файл уже прикреплён к другому носителю.');
            }

            $file->forceFill([
                'attachable_type' => $attachableType,
                'attachable_id' => $attachableId,
                'owner_service' => $ownerService ?? $file->owner_service,
                'owner_purpose' => $purpose ?? $file->owner_purpose,
                'expected_object_revision' => $expectedRevision ?? $file->expected_object_revision,
            ])->save();

            return $file->toData();
        });
    }

    public function hasAttachment(string $attachableType, string $attachableId): bool
    {
        return File::query()
            ->where(column: 'attachable_type', operator: '=', value: $attachableType)
            ->where(column: 'attachable_id', operator: '=', value: $attachableId)
            ->exists();
    }
}
