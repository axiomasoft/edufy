<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Agents;

use LogicException;

final readonly class HomeworkCheckAgent
{
    /** @param array<string, mixed> $input */
    public function buildPrompt(array $input): string
    {
        /** @var callable(array<string, mixed>): string $template */
        $template = require __DIR__.'/Prompts/homework_check.php';

        return $template($input);
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array{ai_feedback: list<array<string, mixed>>, ai_suggested_value: string, ai_confidence: float}
     */
    public function parsePreview(array $output): array
    {
        $preview = $output['preview'] ?? null;
        if (! is_array($preview)) {
            throw new LogicException('Homework check output must contain preview object.');
        }

        $feedback = $preview['ai_feedback'] ?? null;
        if (! is_array($feedback)) {
            throw new LogicException('Homework check preview must contain ai_feedback array.');
        }

        $suggested = $preview['ai_suggested_value'] ?? null;
        if (! is_string($suggested) || $suggested === '') {
            throw new LogicException('Homework check preview must contain ai_suggested_value.');
        }

        $confidence = $preview['ai_confidence'] ?? null;
        if (! is_numeric($confidence)) {
            throw new LogicException('Homework check preview must contain ai_confidence.');
        }

        /** @var list<array<string, mixed>> $feedback */
        return [
            'ai_feedback' => $feedback,
            'ai_suggested_value' => $suggested,
            'ai_confidence' => (float) $confidence,
        ];
    }
}
