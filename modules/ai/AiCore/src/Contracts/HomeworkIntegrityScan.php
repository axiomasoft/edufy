<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface HomeworkIntegrityScan
{
    /** @return list<string> */
    public function returnedSubmissionIdsMissingMark(): array;

    /** @return list<string> */
    public function brokenAiConfirmedMarkIds(): array;

    /** @return list<array{id: string, ai_task_id: string}> */
    public function aiConfirmedMarksWithTask(): array;

    /** @return list<array{id: string, ai_task_id: string}> */
    public function returnedSubmissionsWithTask(): array;
}
