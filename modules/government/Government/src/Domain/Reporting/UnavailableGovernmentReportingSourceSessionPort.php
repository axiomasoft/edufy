<?php

declare(strict_types=1);

namespace Government\Domain\Reporting;

use LogicException;

final readonly class UnavailableGovernmentReportingSourceSessionPort implements GovernmentReportingSourceSessionPort
{
    public function open(string $requestKey, string $generationId, array $selection): array
    {
        throw $this->unavailable();
    }

    public function status(string $sessionId): array
    {
        throw $this->unavailable();
    }

    public function page(
        string $sessionId,
        string $cutId,
        string $stream,
        ?string $schoolId = null,
        ?string $cursor = null,
        int $limit = 100,
    ): array {
        throw $this->unavailable();
    }

    public function seal(string $sessionId, string $requestKey): array
    {
        throw $this->unavailable();
    }

    public function reconcile(
        string $sessionId,
        string $cutId,
        string $consumerRosterDigest,
        string $consumerAggregateDigest,
        string $consumerCoverageDigest,
        array $consumerCounts,
    ): array {
        throw $this->unavailable();
    }

    public function release(string $sessionId, string $requestKey, ?string $receiptDigest = null): array
    {
        throw $this->unavailable();
    }

    private function unavailable(): LogicException
    {
        return new LogicException('Government reporting source session v2 is unavailable: M4/M5/M6/M8/M9 producer session and authority contracts are not configured.');
    }
}
