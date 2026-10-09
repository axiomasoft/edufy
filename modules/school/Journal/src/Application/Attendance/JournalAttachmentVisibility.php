<?php

declare(strict_types=1);

namespace Journal\Application\Attendance;

use Journal\Application\Ports\Files\AttachableVisibility;
use Journal\Application\Ports\Files\FileData;
use Journal\Application\Ports\Files\FileVisibility;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\Submission;

final class JournalAttachmentVisibility implements AttachableVisibility
{
    public function canView(FileData $file, string $actorId): bool
    {
        if ($file->visibility === FileVisibility::Private) {
            return $file->uploadedBy === $actorId;
        }

        return match ($file->attachableType) {
            Submission::class => Submission::query()->find($file->attachableId)?->student_id === $actorId,
            AbsenceEpisode::class => $this->canViewEpisode(file: $file, actorId: $actorId),
            default => false,
        };
    }

    public function canPublish(FileData $file, string $actorId): bool
    {
        return $this->canView(file: $file, actorId: $actorId);
    }

    private function canViewEpisode(FileData $file, string $actorId): bool
    {
        $episode = AbsenceEpisode::query()->find($file->attachableId);

        return $episode !== null && in_array($actorId, [$episode->student_id, $episode->declared_by], true);
    }
}
