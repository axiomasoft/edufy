<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Context;

final readonly class KbInjection
{
    /** @param list<array{entry_id: string, scope: string, mode: string, order: int}> $trace */
    public function __construct(
        public string $text,
        public array $trace,
    ) {}
}
