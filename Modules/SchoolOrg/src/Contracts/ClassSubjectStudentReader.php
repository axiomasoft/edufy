<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface ClassSubjectStudentReader
{
    /** @return list<string> */
    public function studentIds(string $classSubjectId): array;
}
