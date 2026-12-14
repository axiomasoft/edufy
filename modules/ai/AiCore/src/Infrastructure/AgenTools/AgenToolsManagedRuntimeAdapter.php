<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\AgenTools;

use AgenTools\Decider\Decider;
use AgenTools\Decider\PolicySnapshot;
use AgenTools\Decider\RunEvent;
use AgenTools\Decider\RunPhase;
use AgenTools\Decider\RunState;
use AgenTools\Ports\ModelPort;
use AgenTools\Schema\HashProfileVerifier;
use AgenToolsPlatform\Core\Profiles\SessionPin;
use AgenToolsPlatform\Core\Profiles\UseBoundary;
use AiCore\Contracts\Profiles\PedagogicalRuntimePinPort;
use AiCore\Contracts\Runtime\ManagedOutcomeRecoveryDecision;
use AiCore\Contracts\Runtime\ManagedRuntimeBindingReceipt;
use AiCore\Contracts\Runtime\ManagedRuntimePort;
use AiCore\Infrastructure\Journey\DatabaseTextJourneyRecovery;
use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;

final readonly class AgenToolsManagedRuntimeAdapter implements ManagedRuntimePort, PedagogicalRuntimePinPort
{
    public function __construct(private DatabaseTextJourneyRecovery $journal, private HashProfileVerifier $hashes) {}

    public function bindRuntime(string $schoolId, string $sessionId, string $agentCode, string $actorId,
        int $executorEpoch, string $profileDigest, string $consentRef): ManagedRuntimeBindingReceipt
    {
        $key = ['runtime', $sessionId];
        $data = compact('schoolId', 'sessionId', 'agentCode', 'actorId', 'executorEpoch', 'profileDigest', 'consentRef');
        $bound = $this->journal->latest($schoolId, $key);
        if ($executorEpoch < 1 || ($bound !== null && array_intersect_key($bound, $data) !== $data)) {
            throw new DomainException('TEXT_RUNTIME_BINDING_CONFLICT');
        }
        if ($bound === null) {
            $this->journal->append($schoolId, $key, $data);
        }

        return new ManagedRuntimeBindingReceipt(...$data, status: 'bound');
    }

    public function advanceEpoch(string $schoolId, string $sessionId, int $previousEpoch, int $nextEpoch,
        string $reason = 'worker_reclaim'): ManagedRuntimeBindingReceipt
    {
        $key = ['runtime', $sessionId];
        $r = $this->journal->latest($schoolId, $key) ?? throw new DomainException('TEXT_RUNTIME_UNKNOWN');
        $current = $previousEpoch === $r['executorEpoch'] && $nextEpoch > $previousEpoch;
        if ($current) {
            $r['executorEpoch'] = $nextEpoch;
            $r['reason'] = $reason;
            $this->journal->append($schoolId, $key, $r, $r['sequence'] + 1);
        }

        return new ManagedRuntimeBindingReceipt($schoolId, $sessionId, $r['agentCode'], $r['actorId'], $r['executorEpoch'],
            $r['profileDigest'], $r['consentRef'], $current ? 'fenced' : 'stale_epoch_rejected',
            reason: $current ? $reason : 'runtime.stale_epoch_fenced');
    }

    public function assertEpochCurrent(string $schoolId, string $sessionId, int $executorEpoch): bool
    {
        return ($this->journal->latest($schoolId, ['runtime', $sessionId])['executorEpoch'] ?? null) === $executorEpoch;
    }

    /**
     * @param array<string,mixed> $manifest
     * @param array<string,mixed> $request
     * @param Closure():void $beforeSend
     * @param Closure(string):string $beforePublish
     * @return array<string,mixed>
     */
    public function invoke(string $school, string $session, string $operation, int $sequence, int $epoch,
        array $manifest, array $request, Closure $beforeSend, Closure $beforePublish): array
    {
        $provider = $manifest['provider'] ?? null;
        if (DB::transactionLevel() !== 0 || ! app()->bound(ModelPort::class)
            || ! is_string($provider) || $provider === 'fake') {
            throw new DomainException('TEXT_MODEL_NOT_ADMITTED');
        }
        if ($provider !== 'demo.fixed') {
            $settings = config('aicore.providers', [])[$provider] ?? [];
            foreach (['url', 'credential', 'model'] as $field) {
                if (! is_string($settings[$field] ?? null) || trim($settings[$field]) === '') {
                    throw new DomainException('TEXT_MODEL_NOT_ADMITTED');
                }
            }
            if ($settings['model'] !== ($manifest['model_version'] ?? null)) {
                throw new DomainException('TEXT_MODEL_NOT_ADMITTED');
            }
        }
        $model = app(ModelPort::class);
        $turn = $this->hashes->hashV1($school, 'text.turn', [$session, $operation]);
        $policy = new PolicySnapshot($this->hashes->hashV1($school, 'text.policy', $manifest), ['publication'], 1, false);
        $state = new RunState($turn, new RunPhase('queued'), 0, $epoch, '', 0, false, null, []);
        $admit = new RunEvent('turn_admitted', ['history_cursor' => $sequence - 1, 'policy_hash' => $policy->policy_hash]);
        $running = Decider::decide($state, $admit, $policy, now()->getTimestampMs())->next_state;
        $requestHash = $this->hashes->hashV1($school, 'text.request', [$manifest, $request]);
        $dispatch = Decider::decide($running, new RunEvent('context_compiled', ['context_hash' => $requestHash]),
            $policy, now()->getTimestampMs());
        if (($dispatch->intents[0]->intent ?? null) !== 'dispatch') {
            throw new DomainException('TEXT_DISPATCH_REFUSED');
        }
        $attempt = $dispatch->intents[0]->data['attempt_id'];
        $key = ['attempt', $attempt];
        $claim = compact('session', 'operation', 'epoch', 'requestHash', 'manifest', 'attempt');
        $beforeSend();
        if (! $this->assertEpochCurrent($school, $session, $epoch)) {
            throw new DomainException('TEXT_STALE_EPOCH');
        }
        // Both keys are immutable. Never dispatch another model call for an uncertain turn.
        DB::transaction(function () use ($school, $session, $sequence, $key, $claim): void {
            $this->journal->append($school, ['slot', $session, $sequence], $claim);
            $this->journal->append($school, $key, $claim);
        });
        $started = hrtime(true);
        $response = $model->invokeOnce(['attempt_id' => $attempt, 'manifest' => $manifest] + $request);
        $latency = (int) ((hrtime(true) - $started) / 1_000_000);
        $parts = $response['parts'] ?? [];
        if ($response['status'] !== 'completed' || count($parts) !== 1 || ! is_string($parts[0]['text'] ?? null)
            || trim($parts[0]['text']) === '' || ($parts[0]['type'] ?? null) !== 'text') {
            throw new DomainException('TEXT_MODEL_OUTCOME_UNAVAILABLE');
        }
        $receipt = $this->hashes->hashV1($school, 'text.outcome', $response);
        $settled = Decider::decide($dispatch->next_state, new RunEvent('effect_settled', [
            'attempt_id' => $attempt, 'epoch' => $epoch, 'outcome' => ['status' => 'succeeded', 'receipt_hash' => $receipt],
        ]), $policy, now()->getTimestampMs());
        $reply = $beforePublish($parts[0]['text']);
        $publish = Decider::decide($settled->next_state, new RunEvent('guard_evaluated',
            ['guard' => 'publication', 'passed' => true]), $policy, now()->getTimestampMs());
        if (($publish->intents[0]->intent ?? null) !== 'publish' || ! $this->assertEpochCurrent($school, $session, $epoch)) {
            throw new DomainException('TEXT_PUBLICATION_FENCED');
        }

        return $claim + compact('reply', 'latency', 'receipt') + ['usage' => $response['usage'] ?? null,
            'delivery' => $publish->intents[0]->data['delivery_id']];
    }

    public function recoverOutcome(string $schoolId, string $invocationId, string $runId, int $executorEpoch,
        string $requestHash): ManagedOutcomeRecoveryDecision
    {
        $r = $this->journal->latest($schoolId, ['attempt', $invocationId]);
        [$stage, $action] = match (true) {
            $r === null => ['in_flight', 'retain_pending_reconcile'],
            $r['operation'] !== $runId || ! hash_equals($r['requestHash'], $requestHash) => ['conflict', 'reject_hash_mismatch'],
            $r['epoch'] !== $executorEpoch || ! $this->assertEpochCurrent($schoolId, $r['session'], $executorEpoch)
                => ['fenced', 'reject_stale_worker'],
            isset($r['receipt']) => ['complete', 'recheck_publication'],
            default => ['in_flight', 'retain_pending_reconcile'],
        };

        return new ManagedOutcomeRecoveryDecision($invocationId, $runId, $executorEpoch, $stage,
            $stage === 'complete' && isset($r['usage']) ? 'actual' : 'unknown', $action, $requestHash,
            metadata: ['provider_replay' => false, 'session_id' => $r['session'] ?? null]);
    }

    public function verifyIncomingPackagePin(string $package, string $baselineRevision, string $candidateRevision): array
    {
        $changed = $candidateRevision !== $baselineRevision;
        $approved = (config('aicore.text_package_pins', [])[$package] ?? null) === $candidateRevision;

        return ['package' => $package, 'baseline_revision' => $baselineRevision, 'candidate_revision' => $candidateRevision,
            'changed' => $changed, 'static_intake_reused' => ! $changed && $approved,
            'status' => ! $approved ? 'review_required' : ($changed ? 'revalidated_changed_pin' : 'unchanged')];
    }

    public function recordPin(SessionPin $pin, string $compiledDigest): void
    {
        $prior = $this->journal->latest($pin->session->tenant->value, ['pin', $pin->session->value]);
        if ($pin->revision !== ($prior['sequence'] ?? 0) + 1 || trim($compiledDigest) === '') {
            throw new DomainException('TEXT_STALE_PROFILE_PIN');
        }
        $this->journal->append($pin->session->tenant->value, ['pin', $pin->session->value],
            ['profile' => $pin->bundle->ref->value, 'version' => (string) $pin->bundle->version,
                'digest' => $compiledDigest, 'instance' => $pin->instance->value], $pin->revision);
    }

    public function verifyBoundaryAdmission(string $sessionId, string $profileId, string $version,
        string $compiledDigest, UseBoundary $boundary): bool
    {
        $school = $this->journal->school();
        $pin = $this->journal->latest($school, ['pin', $sessionId]);
        $active = config('aicore.text_sessions', [])[$school][$sessionId] ?? [];

        return $pin !== null && $pin['profile'] === $profileId && $pin['version'] === $version
            && $pin['digest'] === $compiledDigest && ($active['enabled'] ?? null) === true
            && ($active['profile_digest'] ?? null) === $compiledDigest
            && in_array($boundary->value, $active['boundaries'] ?? [], true);
    }
}
