<?php

declare(strict_types=1);

namespace AiCore\Application\Usage;

use AiCore\Contracts\Usage\AgentRuntimeUsageFeedPort;
use AiCore\Contracts\Usage\ProviderMonetaryCostPort;
use AiCore\Contracts\Usage\SchoolAiUsageReadAuthorityPort;
use DateTimeImmutable;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

/**
 * Boundary coordinator for school/period AI usage and cost reads (I22).
 *
 * Delegates authority to external azguard stub (SchoolAiUsageReadAuthorityPort), runtime execution
 * metering to external agentools stub (AgentRuntimeUsageFeedPort), and monetary cost resolution to
 * external billium stub (ProviderMonetaryCostPort) without duplicating internal billing or runtime engines.
 */
final readonly class ReadSchoolAiUsage
{
    public function __construct(
        private SchoolAiUsageReadAuthorityPort $authority,
        private AgentRuntimeUsageFeedPort $runtimeFeed,
        private ProviderMonetaryCostPort $monetaryCost,
    ) {}

    /**
     * @return array{
     *     school_id: string,
     *     from_utc: string,
     *     to_utc: string,
     *     period_basis_ref: string,
     *     coverage_status: string,
     *     frontier_revision: int,
     *     queued_count: int,
     *     uncertain_count: int,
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
     *     by_student_bucket: array<string, int>,
     *     items: list<array<string, mixed>>
     * }
     */
    public function read(
        string $callerService,
        ?string $actorCredential,
        string $schoolId,
        string $fromUtc,
        string $toUtc,
        ?string $cursor = null,
        int $limit = 100,
    ): array {
        if ($limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('Invalid school usage page limit.');
        }
        $from = new DateTimeImmutable($fromUtc);
        $to = new DateTimeImmutable($toUtc);
        if ($from >= $to) {
            throw new InvalidArgumentException('School usage window requires half-open [from_utc, to_utc) with from_utc < to_utc.');
        }

        // Enforce azguard read authority BEFORE any runtime feed or monetary cost query.
        $decision = $this->authority->authorizeSchoolPeriodRead(
            callerService: $callerService,
            actorCredential: $actorCredential,
            schoolId: $schoolId,
            fromUtc: $fromUtc,
            toUtc: $toUtc,
            purpose: 'ai.school_usage.read',
        );
        if (! $decision->allowed || $decision->schoolId !== $schoolId) {
            throw new AuthorizationException('School AI usage read denied: '.$decision->reason);
        }

        $feed = $this->runtimeFeed->readSchoolPeriodUsage($schoolId, $fromUtc, $toUtc, $cursor, $limit);

        // Deduplicate by execution_id taking only the highest revision and ignoring retracted revisions.
        $latestByExecution = [];
        foreach ($feed['records'] as $record) {
            $execId = (string) $record['execution_id'];
            $rev = (int) $record['revision'];
            if (! isset($latestByExecution[$execId]) || $rev > $latestByExecution[$execId]['revision']) {
                $latestByExecution[$execId] = $record;
            }
        }

        $runsCount = 0;
        $tokensIn = 0;
        $tokensOut = 0;
        $latencyMsTotal = 0;
        $estimatedCredits = '0.0000';
        $confirmedCredits = '0.0000';
        $hasUnknownConfirmedCredits = false;
        $providerCostStatus = 'known';
        $providerCostTotal = '0.0000';
        $providerCurrency = null;
        $providerBasis = null;
        $byStudentBucket = ['known' => 0, 'not_applicable' => 0, 'unknown' => 0];
        $items = [];

        foreach ($latestByExecution as $record) {
            if (($record['status'] ?? 'active') === 'retracted') {
                continue;
            }
            if (($record['classification'] ?? 'school_metered') !== 'school_metered') {
                continue;
            }

            $runsCount++;
            $in = max(0, (int) ($record['tokens_in'] ?? 0));
            $out = max(0, (int) ($record['tokens_out'] ?? 0));
            $lat = max(0, (int) ($record['latency_ms'] ?? 0));
            $tokensIn += $in;
            $tokensOut += $out;
            $latencyMsTotal += $lat;
            $estimatedCredits = bcadd($estimatedCredits, (string) ($record['estimated_credits'] ?? '0.0000'), 4);

            if (($record['confirmed_credits'] ?? null) === null) {
                $hasUnknownConfirmedCredits = true;
            } else {
                $confirmedCredits = bcadd($confirmedCredits, (string) $record['confirmed_credits'], 4);
            }

            try {
                $cost = $this->monetaryCost->resolveExecutionMonetaryCost(
                    schoolId: $schoolId,
                    executionId: (string) $record['execution_id'],
                    model: $record['model'] ?? null,
                    tokensIn: $in,
                    tokensOut: $out,
                );
            } catch (CapabilityUnavailable) {
                $cost = ['status' => 'unknown', 'amount' => null, 'currency' => null, 'basis' => null];
            }

            if (($cost['status'] ?? 'unknown') !== 'known' || ($cost['amount'] ?? null) === null) {
                $providerCostStatus = 'unknown';
            } else {
                if ($providerCurrency !== null && $providerCurrency !== $cost['currency']) {
                    $providerCostStatus = 'unreconciled';
                } else {
                    $providerCurrency = $cost['currency'];
                    $providerBasis = $cost['basis'] ?? 'billium';
                    $providerCostTotal = bcadd($providerCostTotal, (string) $cost['amount'], 4);
                }
            }

            $studentStatus = (string) ($record['student_status'] ?? 'unknown');
            $studentId = $record['student_id'] ?? null;
            if ($studentStatus === 'not_applicable') {
                $byStudentBucket['not_applicable']++;
            } elseif ($studentStatus === 'known' && is_string($studentId) && $studentId !== '') {
                $byStudentBucket['known']++;
            } else {
                $studentStatus = 'unknown';
                $studentId = null;
                $byStudentBucket['unknown']++;
            }

            $item = [
                'execution_id' => (string) $record['execution_id'],
                'revision' => (int) $record['revision'],
                'agent_code' => (string) $record['agent_code'],
                'model' => $record['model'] ?? null,
                'tokens_in' => $in,
                'tokens_out' => $out,
                'latency_ms' => $lat,
                'estimated_credits' => (string) ($record['estimated_credits'] ?? '0.0000'),
                'confirmed_credits' => $record['confirmed_credits'] ?? null,
                'student_status' => $studentStatus,
                'provider_cost' => $cost,
                'completed_at_utc' => (string) $record['completed_at_utc'],
            ];

            if ($decision->allowPersonDimensions) {
                $item['initiated_by'] = $record['initiated_by'] ?? 'unknown';
                $item['student_id'] = $studentId ?? ($studentStatus === 'not_applicable' ? 'not_applicable' : 'unknown');
            }

            $items[] = $item;
        }

        if ($runsCount === 0) {
            try {
                $probe = $this->monetaryCost->resolveExecutionMonetaryCost($schoolId, '00000000-0000-0000-0000-000000000000', null, 0, 0);
                if (($probe['status'] ?? 'unknown') !== 'known') {
                    $providerCostStatus = 'unknown';
                }
            } catch (CapabilityUnavailable) {
                $providerCostStatus = 'unknown';
            }
        }

        $queuedCount = max(0, (int) ($feed['queued_count'] ?? 0));
        $uncertainCount = max(0, (int) ($feed['uncertain_count'] ?? 0));
        $coverageStatus = (string) ($feed['coverage_status'] ?? 'complete');
        if (($queuedCount > 0 || $uncertainCount > 0) && $coverageStatus === 'complete') {
            $coverageStatus = 'partial';
        }
        $exactTotalRuns = $coverageStatus === 'complete' && $queuedCount === 0 && $uncertainCount === 0
            ? $runsCount
            : null;

        return [
            'school_id' => $schoolId,
            'from_utc' => $fromUtc,
            'to_utc' => $toUtc,
            'period_basis_ref' => (string) ($feed['period_basis_ref'] ?? 'utc_completion'),
            'coverage_status' => $coverageStatus,
            'frontier_revision' => (int) ($feed['frontier_revision'] ?? 0),
            'queued_count' => $queuedCount,
            'uncertain_count' => $uncertainCount,
            'exact_total_runs' => $exactTotalRuns,
            'known_subtotal' => [
                'runs_count' => $runsCount,
                'tokens_in' => $tokensIn,
                'tokens_out' => $tokensOut,
                'latency_ms_total' => $latencyMsTotal,
                'estimated_credits' => $estimatedCredits,
                'confirmed_credits' => $hasUnknownConfirmedCredits ? null : $confirmedCredits,
                'provider_cost' => [
                    'status' => $providerCostStatus,
                    'amount' => $providerCostStatus === 'known' ? $providerCostTotal : null,
                    'currency' => $providerCostStatus === 'known' ? $providerCurrency : null,
                    'basis' => $providerCostStatus === 'known' ? $providerBasis : null,
                ],
            ],
            'by_student_bucket' => $byStudentBucket,
            'items' => $items,
        ];
    }
}
