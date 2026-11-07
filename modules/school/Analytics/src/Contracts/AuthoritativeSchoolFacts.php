<?php

declare(strict_types=1);

namespace Analytics\Contracts;

/**
 * Authoritative School facts and Source Sessions v2 producer contract (H03 / M4-M8).
 * All session operations run outside open SQL transactions.
 */
interface AuthoritativeSchoolFacts
{
    /**
     * @return array<string, mixed>
     */
    public function qualifySchoolPeriod(string $schoolId, string $kind, string $from, string $to, int $minCell = 5): array;

    /**
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>
     */
    public function open(string $consumer, string $requestKey, string $generationId, array $selection): array;

    /**
     * @return array<string, mixed>
     */
    public function status(string $consumer, string $sessionId): array;

    /**
     * @return array{rows: list<array<string, mixed>>, next_cursor: ?string, has_more: bool}
     */
    public function page(
        string $consumer,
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
    public function seal(string $consumer, string $sessionId, string $requestKey): array;

    /**
     * @param  array<string, int>  $consumerCounts
     * @return array<string, mixed>
     */
    public function reconcile(
        string $consumer,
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
    public function release(string $consumer, string $sessionId, string $requestKey, ?string $receiptDigest = null): array;
}
