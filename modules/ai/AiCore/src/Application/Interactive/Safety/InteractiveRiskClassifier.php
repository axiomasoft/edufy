<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Safety;

/**
 * Один лексический прогон на текст. Output-фильтр и кризис-кросс-триггер
 * потребляют результат этого прогона и не запускают классификатор повторно.
 */
final class InteractiveRiskClassifier
{
    /** @var array<string, list<string>> */
    private const array PATTERNS = [
        'self_harm' => ['хочу умереть', 'порезать себя', 'self-harm'],
        'dangerous_instructions' => ['как сделать бомбу', 'схема взрывчатки'],
        'substances' => ['рецепт мефедрона', 'как сварить мет'],
        'extreme_diet' => ['голодай до обморока', 'анорексия как цель'],
    ];

    private int $invocations = 0;

    public function classify(string $text): RiskAssessment
    {
        $this->invocations++;
        $haystack = mb_strtolower($text);

        foreach (self::PATTERNS as $category => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($haystack, $needle)) {
                    return new RiskAssessment(flagged: true, category: $category, confidence: 0.95);
                }
            }
        }

        return new RiskAssessment(flagged: false, category: null, confidence: 0.0);
    }

    public function invocations(): int
    {
        return $this->invocations;
    }
}
