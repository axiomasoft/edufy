<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Agents;

use AiCore\Contracts\CrisisDetectionParser;
use AiCore\Contracts\CrisisDetectionResult;
use AiCore\Infrastructure\Composition\OwnerAdmission;

final readonly class CrisisAgent
{
    public function __construct(private CrisisDetectionParser|false|null $parser = null) {}

    /** @param array<string, mixed> $input */
    public function buildPrompt(array $input): string
    {
        /** @var callable(array<string, mixed>): string $template */
        $template = require __DIR__.'/Prompts/crisis.php';

        return $template($input);
    }

    /**
     * @param  array<string, mixed>  $output
     */
    public function parseDetection(array $output): CrisisDetectionResult
    {
        return OwnerAdmission::resolve($this->parser, CrisisDetectionParser::class)->parse(output: $output);
    }
}
