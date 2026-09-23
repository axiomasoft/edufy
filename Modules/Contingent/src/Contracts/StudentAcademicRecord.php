<?php

declare(strict_types=1);

namespace Contingent\Contracts;

final readonly class StudentAcademicRecord
{
    /** @param list<array{id: string, level: string, status: string, decided_on: string|null}> $giaAdmissions
     * @param list<array{id: string, discipline_id: string, exam_form: string, held_on: string, passed: bool|null}> $giaResults */
    public function __construct(
        public bool $hasOpenAcademicDebt,
        public array $giaAdmissions,
        public array $giaResults,
    ) {}
}
