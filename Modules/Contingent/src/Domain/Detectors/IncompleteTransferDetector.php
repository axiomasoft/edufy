<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

final readonly class IncompleteTransferDetector
{
    public function __construct(private CompletedTransferHistoricalMismatchQuery $query) {}

    /** @return list<string> Completed transfer IDs missing required historical endpoint facts. */
    public function ids(): array
    {
        return $this->query->completedTransferIds();
    }
}
