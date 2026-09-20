<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use LogicException;

final readonly class ContentConsistencyFromAiOutput
{
    /** @param array<string, mixed> $output */
    public function passed(array $output): bool
    {
        if (array_key_exists('passed', $output)) {
            return (bool) $output['passed'];
        }

        $verdict = $output['verdict'] ?? null;
        if (! is_string($verdict) || $verdict === '') {
            throw new LogicException('Выход проверки консистентности должен содержать passed или verdict.');
        }

        return match ($verdict) {
            'consistent', 'pass', 'passed' => true,
            'inconsistent', 'fail', 'failed', 'mismatch' => false,
            default => throw new LogicException('Неизвестный verdict проверки консистентности.'),
        };
    }
}
