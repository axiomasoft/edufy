<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface StudentFileExport
{
    public function export(string $studentId, string $actorId): StudentFile;
}
