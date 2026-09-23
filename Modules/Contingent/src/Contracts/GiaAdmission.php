<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface GiaAdmission
{
    public function isAdmitted(string $studentId, string $academicYearId, string $level): bool;
}
