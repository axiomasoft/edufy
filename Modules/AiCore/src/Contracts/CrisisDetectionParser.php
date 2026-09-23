<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface CrisisDetectionParser
{
    /**
     * @param  array<string, mixed>  $output
     */
    public function parse(array $output): CrisisDetectionResult;
}
