<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Ai;

/**
 * Stub port boundary for school/period AI usage and cost reads from AiCore (backed by external
 * azguard, agentools, and billium).
 *
 * Production binds AiSchoolAiUsageReader (fail-closed) until external packages are wired.
 */
interface SchoolAiUsageReader
{
    /**
     * @return array{
     *     school_id: string,
     *     from_utc: string,
     *     to_utc: string,
     *     coverage_status: string,
     *     frontier_revision: int,
     *     exact_total_runs: ?int,
     *     known_subtotal: array{
     *         runs_count: int,
     *         tokens_in: int,
     *         tokens_out: int,
     *         latency_ms_total: int,
     *         estimated_credits: string,
     *         confirmed_credits: ?string,
     *         provider_cost: array{status: string, amount: ?string, currency: ?string, basis: ?string}
     *     },
     *     revisions?: list<array{execution_id: string, revision: int, predecessor_revision?: ?int, tokens_in: int, tokens_out: int, payload_hash: string}>
     * }
     */
    public function readPeriod(
        string $schoolId,
        string $fromUtc,
        string $toUtc,
        ?string $actorCredential = null,
    ): array;
}
