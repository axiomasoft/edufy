<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/CrisisDetectionParser (owner: ai); disposition pending:C4.2 (A2.4). */
interface CrisisDetectionParser
{
    /**
     * @param  array<string, mixed>  $output
     */
    public function parse(array $output): CrisisDetectionResult;
}
