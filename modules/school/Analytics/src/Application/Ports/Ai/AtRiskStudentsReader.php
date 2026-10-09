<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/AtRiskStudentsReader (owner: ai); disposition pending:C4.2 (A2.5). */
interface AtRiskStudentsReader
{
    /**
     * @param  list<string>  $studentIds
     */
    public function countBelowThreshold(array $studentIds, float $threshold): int;
}
