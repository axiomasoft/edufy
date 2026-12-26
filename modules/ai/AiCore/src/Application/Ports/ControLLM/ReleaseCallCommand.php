<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

final readonly class ReleaseCallCommand
{
    public function __construct(
        public string $callId,
    ) {}
}
