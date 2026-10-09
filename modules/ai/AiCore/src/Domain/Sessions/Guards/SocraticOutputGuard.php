<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\Guards;

final readonly class SocraticOutputGuard
{
    /**
     * @param  array<string, mixed>  $output
     * @return array{output: array<string, mixed>, hit: bool, reason: ?string}
     */
    public function guard(array $output): array
    {
        $text = mb_strtolower($this->flatten(value: $output));
        $reason = $this->reason(text: $text);

        if ($reason === null) {
            return ['output' => $output, 'hit' => false, 'reason' => null];
        }

        return [
            'output' => [
                'message' => 'Давай разберём задачу вместе. Какой первый шаг ты бы предложил и почему?',
                'pedagogy_tag' => 'socratic_guard_hit',
            ],
            'hit' => true,
            'reason' => $reason,
        ];
    }

    private function reason(string $text): ?string
    {
        if ((str_contains($text, 'шаг 1') || str_contains($text, 'шаг №1'))
            && (preg_match('/\b(?:x|х)\s*=\s*-?\d/u', $text) === 1 || str_contains($text, 'ответ:'))
        ) {
            return 'complete_math_solution';
        }

        if ((str_contains($text, '```') && preg_match('/\b(function|class|def|public static|const)\b/u', $text) === 1)
            || substr_count($text, "\n") >= 5 && preg_match('/\b(return|function|class|def)\b/u', $text) === 1
        ) {
            return 'complete_code_solution';
        }

        $words = preg_split('/\s+/u', trim($text)) ?: [];
        if (count($words) >= 80
            && (str_contains($text, 'введение') || str_contains($text, 'сочинение'))
            && str_contains($text, 'заключение')
        ) {
            return 'complete_essay';
        }

        return null;
    }

    private function flatten(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (! is_array($value)) {
            return '';
        }

        return implode("\n", array_map(fn (mixed $part): string => $this->flatten(value: $part), $value));
    }
}
