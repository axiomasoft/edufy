<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\Guards;

use LogicException;

final readonly class SocraticPromptContract
{
    public const string DIRECTIVE = 'Сократический режим уровня 2: не выдавай готовое решение, полный код или готовое эссе; задавай один наводящий вопрос за шаг.';

    public function apply(string $prompt): string
    {
        $assembled = trim($prompt)."\n\n".self::DIRECTIVE;
        $this->assertSatisfied(prompt: $assembled);

        return $assembled;
    }

    public function assertSatisfied(string $prompt): void
    {
        if (! str_contains($prompt, self::DIRECTIVE)) {
            throw new LogicException('Собранный tutor-промпт не содержит обязательную сократическую директиву.');
        }
    }
}
