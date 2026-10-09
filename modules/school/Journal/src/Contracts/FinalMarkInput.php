<?php

declare(strict_types=1);

namespace Journal\Contracts;

final readonly class FinalMarkInput
{
    /** @param list<string> $termIds */
    public function __construct(
        public string $studentId,
        public string $classSubjectId,
        public string $academicYearId,
        public string $kind,
        public string $actorId,
        public bool $confirmed,
        public array $termIds = [],
        public ?string $examMarkId = null,
        public ?string $manualValue = null,
    ) {}
}
