<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/ErasurePortResult (owner: platform); owning protocol not configured. */
final readonly class ErasurePortResult
{
    /** @param array<string, int> $counts */
    public function __construct(
        public bool $implemented,
        public bool $success,
        public array $counts = [],
        public ?string $failureReason = null,
    ) {}

    public function failed(): bool
    {
        return ! $this->implemented || ! $this->success;
    }
}
