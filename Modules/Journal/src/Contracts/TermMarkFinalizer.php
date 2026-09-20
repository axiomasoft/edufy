<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface TermMarkFinalizer
{
    /**
     * @param  non-empty-list<string>  $classSubjectIds
     * @return array<string, TermMarkCalculation> class-subject ID => calculation
     */
    public function preview(string $studentId, string $termId, array $classSubjectIds, string $actorId): array;

    /**
     * @param  non-empty-list<string>  $classSubjectIds
     * @return array<string, MarkData> class-subject ID => finalized mark
     */
    public function finalize(string $studentId, string $termId, array $classSubjectIds, string $actorId, bool $confirmed = false): array;

    public function finalizeFinal(FinalMarkInput $input): MarkData;

    public function correct(string $markId, string $value, string $actorId): MarkData;
}
