<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface AtRiskStudentsReader
{
    /**
     * @param  list<string>  $studentIds
     */
    public function countBelowThreshold(array $studentIds, float $threshold): int;
}
