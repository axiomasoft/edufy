<?php

declare(strict_types=1);

namespace Social\Application\Resolvers;

use Social\Domain\Enums\AgeBand;

final readonly class ResolvedActor
{
    public function __construct(
        public string $userId,
        public AgeBand $ageBand,
        public bool $isServiceActor,
    ) {}

    public function isMinor(): bool
    {
        return $this->ageBand->isMinor();
    }
}
