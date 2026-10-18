<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/CrisisDetectionParser (owner: ai); owner integration pending. */
interface CrisisDetectionParser
{
    /**
     * @param  array<string, mixed>  $output
     */
    public function parse(array $output): CrisisDetectionResult;
}
