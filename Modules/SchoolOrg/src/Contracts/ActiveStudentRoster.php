<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface ActiveStudentRoster
{
    /** @return list<string> */
    public function forClass(string $classId): array;

    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public function among(array $studentIds): array;
}
