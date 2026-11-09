<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use AiCore\Contracts\HomeworkIntegrityScan;
use AiCore\Infrastructure\Composition\OwnerAdmission;

final readonly class AtomicHomeworkMarkDetector
{
    public function __construct(private HomeworkIntegrityScan|false|null $scan = null) {}

    /** @return list<string> Returned submissions missing mark_id. */
    public function submissionIds(): array
    {
        return OwnerAdmission::resolve($this->scan, HomeworkIntegrityScan::class)->returnedSubmissionIdsMissingMark();
    }

    /** @return list<string> ai_confirmed marks whose submission pair is broken. */
    public function markIds(): array
    {
        return OwnerAdmission::resolve($this->scan, HomeworkIntegrityScan::class)->brokenAiConfirmedMarkIds();
    }
}
