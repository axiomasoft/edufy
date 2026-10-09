<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/ErasurePortResult (owner: platform); disposition pending:B4.1 (A2.5). */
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
