<?php

declare(strict_types=1);

namespace Government\Domain\Reporting;

/**
 * Consumer port for the School authoritative reporting Source Sessions v2 protocol (H03 / M4-M9).
 * Production binds UnavailableGovernmentReportingSourceSessionPort (fail-closed) until M4-M9 live contracts are attached.
 */
interface GovernmentReportingSourceSessionPort
{
    /**
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>
     */
    public function open(string $requestKey, string $generationId, array $selection): array;

    /**
     * @return array<string, mixed>
     */
    public function status(string $sessionId): array;

    /**
     * @return array{rows: list<array<string, mixed>>, next_cursor: ?string, has_more: bool}
     */
    public function page(
        string $sessionId,
        string $cutId,
        string $stream,
        ?string $schoolId = null,
        ?string $cursor = null,
        int $limit = 100,
    ): array;

    /**
     * @return array<string, mixed>
     */
    public function seal(string $sessionId, string $requestKey): array;

    /**
     * @param  array<string, int>  $consumerCounts
     * @return array<string, mixed>
     */
    public function reconcile(
        string $sessionId,
        string $cutId,
        string $consumerRosterDigest,
        string $consumerAggregateDigest,
        string $consumerCoverageDigest,
        array $consumerCounts,
    ): array;

    /**
     * @return array<string, mixed>
     */
    public function release(string $sessionId, string $requestKey, ?string $receiptDigest = null): array;
}
