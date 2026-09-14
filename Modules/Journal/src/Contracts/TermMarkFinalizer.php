<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface TermMarkFinalizer
{
    /** @return array<string, TermMarkCalculation> class-subject ID => calculation */
    public function preview(string $studentId, string $termId, string $actorId): array;

    /** @return array<string, MarkData> class-subject ID => finalized mark */
    public function finalize(string $studentId, string $termId, string $actorId, bool $confirmed = false): array;

    public function correct(string $markId, string $value, string $actorId): MarkData;
}
