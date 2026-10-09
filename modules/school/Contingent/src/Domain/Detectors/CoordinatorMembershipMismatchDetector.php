<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

final readonly class CoordinatorMembershipMismatchDetector
{
    public function __construct(private CompletedTransferHistoricalMismatchQuery $query) {}

    /** @return list<string> Completed transfer IDs whose required historical episodes disagree. */
    public function transferIds(): array
    {
        return $this->query->completedTransferIds();
    }
}
