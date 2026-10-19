<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface RelocationRouter
{
    public function classify(string $studentId, string $schoolId, string $route, string $actorId): string;
}
