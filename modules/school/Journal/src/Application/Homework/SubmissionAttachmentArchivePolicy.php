<?php

declare(strict_types=1);

namespace Journal\Application\Homework;

use Journal\Application\Ports\Files\AttachmentArchivePolicy;
use Journal\Domain\Models\Submission;

final readonly class SubmissionAttachmentArchivePolicy implements AttachmentArchivePolicy
{
    public function isArchived(string $attachableId): bool
    {
        $submission = Submission::query()->whereKey($attachableId)->lockForUpdate()->firstOrFail();

        return $submission->status->value === 'returned';
    }
}
