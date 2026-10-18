<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/ErasurePortResult (owner: platform); owning platform protocol unavailable. */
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
