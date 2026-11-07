<?php

declare(strict_types=1);

namespace Analytics\Application\Usage;

use Analytics\Application\Ports\Ai\SchoolAiUsageReader;
use Analytics\Application\Sources\BillingSource;
use DateTimeImmutable;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * School analytics projection coordinator for AI usage and credit burn rate (I22).
 *
 * Preserves truthful missing/unknown/unreconciled/partial states and idempotent source revision
 * replacement without conflating null burn rate or unknown Billium provider cost with zero usage.
 */
final readonly class ReadSchoolAiUsageSummary
{
    public function __construct(
        private SchoolAiUsageReader $aiUsage,
        private BillingSource $billing,
    ) {}

    /**
     * @return array{
     *     school_id: string,
     *     from_utc: string,
     *     to_utc: string,
     *     coverage_status: string,
     *     reconciliation_status: string,
     *     burn_rate_percent: ?string,
     *     exact_total_runs: ?int,
     *     known_subtotal: array<string, mixed>
     * }
     */
    public function summarize(
        string $schoolId,
        DateTimeImmutable $date,
        string $fromUtc,
        string $toUtc,
        ?string $actorCredential = null,
    ): array {
        $snapshot = $this->aiUsage->readPeriod($schoolId, $fromUtc, $toUtc, $actorCredential);

        try {
            $burnRate = $this->billing->burnRatePercent($schoolId, $date);
            $billingAvailable = true;
        } catch (CapabilityUnavailable) {
            $burnRate = null;
            $billingAvailable = false;
        }

        $reconciliationStatus = 'reconciled';
        $seenRevisions = [];
        foreach ($snapshot['revisions'] ?? [] as $rev) {
            $execId = (string) $rev['execution_id'];
            $r = (int) $rev['revision'];
            $hash = (string) $rev['payload_hash'];
            $pred = $rev['predecessor_revision'] ?? ($r > 1 ? $r - 1 : null);

            if (isset($seenRevisions[$execId][$r])) {
                if ($seenRevisions[$execId][$r]['hash'] !== $hash) {
                    $reconciliationStatus = 'unreconciled';
                }

                continue;
            }
            if ($pred !== null && ! isset($seenRevisions[$execId][$pred])) {
                $reconciliationStatus = 'unreconciled';
            }
            $seenRevisions[$execId][$r] = ['hash' => $hash, 'tokens_in' => (int) $rev['tokens_in'], 'tokens_out' => (int) $rev['tokens_out']];
        }

        $coverageStatus = (string) ($snapshot['coverage_status'] ?? 'unknown');
        if ($reconciliationStatus === 'unreconciled') {
            $coverageStatus = 'unreconciled';
        } elseif (! $billingAvailable && $reconciliationStatus === 'reconciled') {
            $reconciliationStatus = 'unknown';
        }

        return [
            'school_id' => $schoolId,
            'from_utc' => $fromUtc,
            'to_utc' => $toUtc,
            'coverage_status' => $coverageStatus,
            'reconciliation_status' => $reconciliationStatus,
            'burn_rate_percent' => $burnRate,
            'exact_total_runs' => $coverageStatus === 'complete' ? ($snapshot['exact_total_runs'] ?? null) : null,
            'known_subtotal' => $snapshot['known_subtotal'],
        ];
    }
}
