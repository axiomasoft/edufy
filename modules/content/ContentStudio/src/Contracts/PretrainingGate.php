<?php

declare(strict_types=1);

namespace ContentStudio\Contracts;

interface PretrainingGate
{
    public function isSatisfied(string $studentId, string $topicId): bool;
}
