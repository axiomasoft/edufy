<?php

declare(strict_types=1);

namespace Journal\Application\Attendance;

use Files\Contracts\AttachableVisibility;
use Files\Domain\Enums\FileVisibility;
use Files\Domain\Models\File;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\Submission;

final class JournalAttachmentVisibility implements AttachableVisibility
{
    public function canView(File $file, string $actorId): bool
    {
        if ($file->visibility === FileVisibility::Private) {
            return $file->uploaded_by === $actorId;
        }

        return match ($file->attachable_type) {
            Submission::class => Submission::query()->find($file->attachable_id)?->student_id === $actorId,
            AbsenceEpisode::class => $this->canViewEpisode(file: $file, actorId: $actorId),
            default => false,
        };
    }

    public function canPublish(File $file, string $actorId): bool
    {
        return $this->canView(file: $file, actorId: $actorId);
    }

    private function canViewEpisode(File $file, string $actorId): bool
    {
        $episode = AbsenceEpisode::query()->find($file->attachable_id);

        return $episode !== null && in_array($actorId, [$episode->student_id, $episode->declared_by], true);
    }
}
