<?php

declare(strict_types=1);

namespace AiCore\Contracts\Usage;

/**
 * Stub port boundary for external agentools runtime execution usage metering feed (I22 M1/M2/M3).
 *
 * Production binds UnavailableAgentRuntimeUsageFeed until external agentools integration is wired.
 */
interface AgentRuntimeUsageFeedPort
{
    /**
     * @return array{
     *     coverage_status: string,
     *     period_basis_ref: string,
     *     frontier_revision: int,
     *     queued_count: int,
     *     uncertain_count: int,
     *     records: list<array{
     *         execution_id: string,
     *         revision: int,
     *         status: string,
     *         classification: string,
     *         agent_code: string,
     *         model: ?string,
     *         tokens_in: int,
     *         tokens_out: int,
     *         latency_ms: int,
     *         estimated_credits: string,
     *         confirmed_credits: ?string,
     *         initiated_by: ?string,
     *         student_id: ?string,
     *         student_status: string,
     *         completed_at_utc: string
     *     }>
     * }
     */
    public function readSchoolPeriodUsage(
        string $schoolId,
        string $fromUtc,
        string $toUtc,
        ?string $cursor = null,
        int $limit = 100,
    ): array;
}
