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
            Submission::class => $this->canViewSubmission(file: $file, actorId: $actorId),
            AbsenceEpisode::class => $this->canViewEpisode(file: $file, actorId: $actorId),
            default => false,
        };
    }

    private function canViewSubmission(FileData $file, string $actorId): bool
    {
        $submission = $this->submissionInFileSchool($file);

        return $submission instanceof Submission && $submission->student_id === $actorId;
    }

    public function canPublish(FileData $file, string $actorId): bool
    {
        return $this->canView(file: $file, actorId: $actorId);
    }

    private function canViewEpisode(FileData $file, string $actorId): bool
    {
        $episode = $this->episodeInFileSchool($file);

        return $episode !== null && in_array($actorId, [$episode->student_id, $episode->declared_by], true);
    }

    private function submissionInFileSchool(FileData $file): ?Submission
    {
        if (! is_string($file->attachableId) || ! is_string($file->schoolId)) {
            return null;
        }
        $submission = Submission::query()->whereKey($file->attachableId)->where('school_id', $file->schoolId)->first();

        return $submission instanceof Submission && strcasecmp($submission->school_id, $file->schoolId) === 0 ? $submission : null;
    }

    private function episodeInFileSchool(FileData $file): ?AbsenceEpisode
    {
        if (! is_string($file->attachableId) || ! is_string($file->schoolId)) {
            return null;
        }
        $episode = AbsenceEpisode::query()->whereKey($file->attachableId)->where('school_id', $file->schoolId)->first();

        return $episode instanceof AbsenceEpisode && strcasecmp((string) $episode->school_id, $file->schoolId) === 0 ? $episode : null;
    }
}
