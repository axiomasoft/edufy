<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Contracts\ArchiveAttachments as ArchiveAttachmentsContract;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\Hold as HoldContract;
use Files\Domain\Models\File;
use LogicException;

final readonly class ArchiveAttachments implements ArchiveAttachmentsContract
{
    // D243: the canonical ordinary educational-attachment term; archive guards remain decisive by reason.
    private const int ArchiveHoldDays = 730;

    public function __construct(
        private AttachableRegistry $registry,
        private HoldContract $hold,
    ) {}

    public function archive(string $attachableType, string $attachableId): void
    {
        if (! $this->registry->isArchived(attachableType: $attachableType, attachableId: $attachableId)) {
            return;
        }

        $fileIds = File::query()
            ->where('attachable_type', $attachableType)
            ->where('attachable_id', $attachableId)
            ->orderBy('id')
            ->pluck('id');

        foreach ($fileIds as $fileId) {
            if (! is_string($fileId)) {
                throw new LogicException('Идентификатор вложения должен быть строкой.');
            }

            $this->hold(fileId: $fileId);
        }
    }

    public function archiveFileIfArchived(string $attachableType, string $attachableId, string $fileId): bool
    {
        if (! $this->registry->isArchived(attachableType: $attachableType, attachableId: $attachableId)) {
            return false;
        }

        $this->hold(fileId: $fileId);

        return true;
    }

    private function hold(string $fileId): void
    {
        $this->hold->hold(
            fileId: $fileId,
            until: now()->addDays(self::ArchiveHoldDays),
            reason: 'academic_archive',
        );
    }
}
