<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Safety;

final readonly class SessionUtterance
{
    public function __construct(
        public string $ref,
        public string $role,
        public string $text,
    ) {}
}
