<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface SubmissionWriter
{
    /** @param array<string, mixed>|null $answers */
    public function submit(string $submissionId, string $studentId, ?string $contentText = null, ?array $answers = null): void;

    public function createRetake(string $submissionId, string $actorId): string;
}
