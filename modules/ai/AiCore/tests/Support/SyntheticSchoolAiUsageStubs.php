<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Contracts\Usage\AgentRuntimeUsageFeedPort;
use AiCore\Contracts\Usage\ProviderMonetaryCostPort;
use AiCore\Contracts\Usage\SchoolAiUsageReadAuthorityDecision;
use AiCore\Contracts\Usage\SchoolAiUsageReadAuthorityPort;

/**
 * SYNTHETIC test stubs for external azguard (permissions), agentools (AI runtime feed),
 * and billium (provider monetary cost) integration boundaries.
 */
final class SyntheticSchoolAiUsageStubs implements AgentRuntimeUsageFeedPort, ProviderMonetaryCostPort, SchoolAiUsageReadAuthorityPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_AZGUARD_AGENTOOLS_BILLIUM_STUB';

    /** @var array<string, array{actor_id: string, school_id: string, allow_person: bool, revoked: bool}> */
    private array $credentials = [];

    /** @var array<string, array<string, mixed>> */
    private array $feedsBySchool = [];

    /** @var array<string, array{status: string, amount: ?string, currency: ?string, basis: ?string}> */
    private array $costsByExecution = [];

    public int $feedReadsCount = 0;

    public function grantReadCredential(
        string $credential,
        string $actorId,
        string $schoolId,
        bool $allowPersonDimensions = false,
        bool $revoked = false,
    ): void {
        $this->credentials[$credential] = [
            'actor_id' => $actorId,
            'school_id' => $schoolId,
            'allow_person' => $allowPersonDimensions,
            'revoked' => $revoked,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    public function seedSchoolFeed(
        string $schoolId,
        array $records,
        string $coverageStatus = 'complete',
        int $frontierRevision = 1,
        int $queuedCount = 0,
        int $uncertainCount = 0,
        string $periodBasisRef = 'utc_completion',
    ): void {
        $this->feedsBySchool[$schoolId] = [
            'coverage_status' => $coverageStatus,
            'period_basis_ref' => $periodBasisRef,
            'frontier_revision' => $frontierRevision,
            'queued_count' => $queuedCount,
            'uncertain_count' => $uncertainCount,
            'records' => $records,
        ];
    }

    public function seedMonetaryCost(
        string $executionId,
        string $status = 'known',
        ?string $amount = '0.0250',
        ?string $currency = 'RUB',
        ?string $basis = 'billium_synthetic',
    ): void {
        $this->costsByExecution[$executionId] = [
            'status' => $status,
            'amount' => $amount,
            'currency' => $currency,
            'basis' => $basis,
        ];
    }

    public function authorizeSchoolPeriodRead(
        string $callerService,
        ?string $actorCredential,
        string $schoolId,
        string $fromUtc,
        string $toUtc,
        string $purpose = 'ai.school_usage.read',
    ): SchoolAiUsageReadAuthorityDecision {
        if ($actorCredential === null || trim($actorCredential) === '') {
            return SchoolAiUsageReadAuthorityDecision::deny('azguard.null_credential');
        }
        if ($purpose !== 'ai.school_usage.read') {
            return SchoolAiUsageReadAuthorityDecision::deny('azguard.purpose_mismatch');
        }
        $grant = $this->credentials[$actorCredential] ?? null;
        if ($grant === null) {
            return SchoolAiUsageReadAuthorityDecision::deny('azguard.unauthenticated');
        }
        if ($grant['revoked']) {
            return SchoolAiUsageReadAuthorityDecision::deny('azguard.principal_revoked_or_expired');
        }
        if ($grant['school_id'] !== $schoolId) {
            return SchoolAiUsageReadAuthorityDecision::deny('azguard.school_scope_mismatch');
        }

        return SchoolAiUsageReadAuthorityDecision::allow(
            actorId: $grant['actor_id'],
            schoolId: $schoolId,
            allowedDimensions: ['school', 'agent_code', 'model'],
            allowPersonDimensions: $grant['allow_person'],
            reason: 'azguard.synthetic_authorized',
            metadata: ['witness' => self::WITNESS_KIND, 'caller' => $callerService, 'from_utc' => $fromUtc, 'to_utc' => $toUtc],
        );
    }

    public function readSchoolPeriodUsage(
        string $schoolId,
        string $fromUtc,
        string $toUtc,
        ?string $cursor = null,
        int $limit = 100,
    ): array {
        $this->feedReadsCount++;

        return $this->feedsBySchool[$schoolId] ?? [
            'coverage_status' => 'complete',
            'period_basis_ref' => 'utc_completion',
            'frontier_revision' => 0,
            'queued_count' => 0,
            'uncertain_count' => 0,
            'records' => [],
        ];
    }

    public function resolveExecutionMonetaryCost(
        string $schoolId,
        string $executionId,
        ?string $model,
        int $tokensIn,
        int $tokensOut,
    ): array {
        return $this->costsByExecution[$executionId] ?? [
            'status' => 'unknown',
            'amount' => null,
            'currency' => null,
            'basis' => null,
        ];
    }
}
