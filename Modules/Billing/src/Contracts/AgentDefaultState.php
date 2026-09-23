<?php

declare(strict_types=1);

namespace Billing\Contracts;

final readonly class AgentDefaultState
{
    public function __construct(
        public string $id,
        public bool $enabled,
    ) {}
}
