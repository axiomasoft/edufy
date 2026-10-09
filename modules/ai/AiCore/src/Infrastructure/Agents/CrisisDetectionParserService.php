<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Agents;

use AiCore\Contracts\CrisisDetectionParser;
use AiCore\Contracts\CrisisDetectionResult;
use LogicException;

final readonly class CrisisDetectionParserService implements CrisisDetectionParser
{
    /**
     * @param  array<string, mixed>  $output
     */
    public function parse(array $output): CrisisDetectionResult
    {
        $detected = $output['detected'] ?? null;
        $category = $output['category'] ?? null;
        $confidence = $output['confidence'] ?? null;

        if (! is_bool($detected) || ! is_string($category) || $category === '' || ! is_numeric($confidence)) {
            throw new LogicException('Crisis output must contain detected, category and confidence.');
        }

        $excerpt = $output['excerpt'] ?? null;

        return new CrisisDetectionResult(
            detected: $detected,
            category: $category,
            confidence: (float) $confidence,
            excerpt: is_string($excerpt) && $excerpt !== '' ? $excerpt : null,
        );
    }
}
