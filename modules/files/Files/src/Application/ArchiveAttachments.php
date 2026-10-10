<?php

declare(strict_types=1);

namespace Files\Application;

use Files\Contracts\ArchiveAttachments as ArchiveAttachmentsContract;
use Files\Contracts\AttachableRegistry;
use Files\Contracts\Hold as HoldContract;
use Files\Contracts\ReleaseHold;
use Files\Domain\Models\File;
use LogicException;

final readonly class ArchiveAttachments implements ArchiveAttachmentsContract
{
    // D243: the canonical ordinary educational-attachment term; archive guards remain decisive by reason.
    private const int ArchiveHoldDays = 730;

    public function __construct(
        private AttachableRegistry $registry,
        private HoldContract $hold,
        private ReleaseHold $release,
    ) {}

    public function archive(string $attachableType, string $attachableId): void
    {
        if (LocalAttachable::is($attachableType) && (! $this->registry->has($attachableType) || ! $this->registry->isArchived(attachableType: $attachableType, attachableId: $attachableId))) {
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
        if (LocalAttachable::is($attachableType) && (! $this->registry->has($attachableType) || ! $this->registry->isArchived(attachableType: $attachableType, attachableId: $attachableId))) {
            return false;
        }

        $this->hold(fileId: $fileId);

        return true;
    }

    public function releaseExpired(string $attachableType, string $attachableId): bool
    {
        if (LocalAttachable::is($attachableType) && $this->registry->has($attachableType) && $this->registry->isArchived(attachableType: $attachableType, attachableId: $attachableId)) {
            throw new LogicException('Archive retention has not expired.');
        }
        $files = File::query()->where('attachable_type', $attachableType)->where('attachable_id', $attachableId)->orderBy('id')->lockForUpdate()->get();
        foreach ($files as $file) {
            if ($file->retention_hold_reason === 'legal_hold'
                || ($file->retention_hold_reason === 'investigation' && $file->retention_hold_until?->isFuture())) {
                return false;
            }
        }
        foreach ($files as $file) {
            if ($file->retention_hold_reason === 'academic_archive') {
                $this->release->release(fileId: $file->id);
            }
        }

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
