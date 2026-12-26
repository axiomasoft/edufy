<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Journey;

use AgenTools\Schema\CanonProfile;
use AgenTools\Schema\HashProfileVerifier;
use AiCore\Contracts\Journey\TextJourneyRecoveryDecision;
use AiCore\Contracts\Journey\TextJourneyRecoveryPort;
use AiCore\Contracts\Runtime\ManagedRuntimePort;
use AiCore\Domain\Models\WireCommand;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Immutable local command receipts. The unique command key is the compare-and-set fence. */
final readonly class DatabaseTextJourneyRecovery implements TextJourneyRecoveryPort
{
    private const CALLER = 'ai.text-journey';

    public function __construct(private TenantContext $tenant, private HashProfileVerifier $hashes) {}

    public function school(): string
    {
        $school = $this->tenant->key()->storedId();

        return $school ?? throw new DomainException('TEXT_SCHOOL_REQUIRED');
    }

    /** @param list<string|int> $key */
    private function binding(string $school, array $key): string
    {
        TenantKey::assertColumn($this->tenant, $school);

        return $this->hashes->hashV1($school, 'text.command', $key);
    }

    /**
     * @param  list<string|int>  $key
     * @return array<string,mixed>|null
     */
    public function latest(string $school, array $key): ?array
    {
        $binding = $this->binding($school, $key);
        $row = DB::table((new WireCommand)->getTable())
            ->where('caller_service', self::CALLER)->where('authorization_binding', $binding)
            ->orderByRaw("CAST(response_body->>'sequence' AS BIGINT) DESC")->first(['response_body', 'input_hash']);
        if ($row === null) {
            return null;
        }
        $envelope = json_decode($row->response_body, true, flags: JSON_THROW_ON_ERROR);
        $receipt = json_decode(Crypt::decryptString($envelope['sealed']), true, flags: JSON_THROW_ON_ERROR);
        if ($receipt['binding'] !== $binding || $receipt['sequence'] !== $envelope['sequence']) {
            throw new DomainException('TEXT_RECEIPT_MISMATCH');
        }

        $tagged = str_starts_with($row->input_hash, 'jcs-sha256-v1:');
        $this->hashes->verifyStored($binding.':'.$receipt['sequence'],
            $tagged ? CanonProfile::Rfc8785V1 : CanonProfile::Legacy202609Untagged,
            'sha-256:'.($tagged ? substr($row->input_hash, strlen('jcs-sha256-v1:')) : $row->input_hash),
            $school, 'text.receipt', $receipt);

        return $receipt;
    }

    /**
     * The claim must commit before external dispatch. Two writers at the same sequence cannot both win.
     *
     * @param  list<string|int>  $key
     * @param  array<string,mixed>  $data
     */
    public function append(string $school, array $key, array $data, int $sequence = 1): void
    {
        $binding = $this->binding($school, $key);
        $receipt = compact('binding', 'sequence') + $data;
        $hash = $this->hashes->hashV1($school, 'text.receipt', $receipt);
        WireCommand::recordOutcome(self::CALLER, $binding.':'.$sequence, 'jcs-sha256-v1:'.substr($hash, strlen('sha-256:')),
            $binding, ['sequence' => $sequence, 'sealed' => Crypt::encryptString(json_encode($receipt, JSON_THROW_ON_ERROR))]);
    }

    public function qualifySafetyAndRecoveryMatrix(string $schoolId, string $sessionId, string $learnerId,
        string $scenario, array $context = []): TextJourneyRecoveryDecision
    {
        $session = $this->latest($schoolId, ['session', $sessionId]);
        $allowed = $session !== null && $session['learnerId'] === $learnerId
            && ($context['consent_ref'] ?? null) === $session['consentRef']
            && ($context['usage_certainty'] ?? null) === 'actual'
            && ($context['safety_gate_ready'] ?? null) === true;
        $epoch = $this->latest($schoolId, ['runtime', $sessionId])['executorEpoch'] ?? 0;

        return new TextJourneyRecoveryDecision($schoolId, $sessionId, $scenario,
            $allowed ? 'recheck_required' : 'suppressed', 'retain', false, $epoch);
    }

    public function recoverInterruptedTurn(string $schoolId, string $sessionId, string $executionId,
        string $invocationId, int $executorEpoch, string $requestHash, string $consentStatus = 'active',
        string $usageCertainty = 'actual'): TextJourneyRecoveryDecision
    {
        $result = app(ManagedRuntimePort::class)->recoverOutcome($schoolId, $invocationId, $executionId,
            $executorEpoch, $requestHash);
        $complete = $result->stage === 'complete' && $result->certainty === 'actual' && ($result->metadata['session_id'] ?? null) === $sessionId
            && $consentStatus === 'active' && $usageCertainty === 'actual';

        // Never disclose stored text through recovery. Replay goes through current publication guards.
        return new TextJourneyRecoveryDecision($schoolId, $sessionId, 'interrupted_turn',
            $complete ? 'recovered_complete' : 'reconciliation_required', 'retain', false, $executorEpoch,
            metadata: ['provider_replay' => false, 'zero_cost_fabricated' => false]);
    }
}
