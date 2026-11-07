<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Contracts\ChatTranscript\AssistantTranscriptBridgePort;
use AiCore\Contracts\ChatTranscript\AsyncSourceCustodyPort;
use AiCore\Contracts\ChatTranscript\SourceCustodyDecision;
use AiCore\Contracts\ChatTranscript\TranscriptBridgeReceipt;
use AiCore\Contracts\Runtime\ManagedOutcomeRecoveryDecision;
use AiCore\Contracts\Runtime\ManagedRuntimeBindingReceipt;
use AiCore\Contracts\Runtime\ManagedRuntimePort;
use DomainException;

/**
 * SYNTHETIC test witness for P08 (I27-I31): Managed AgenTools runtime binding,
 * bounded outcome recovery, async source custody, and durable assistant transcript bridge.
 */
final class SyntheticP08RuntimeWitnesses implements AssistantTranscriptBridgePort, AsyncSourceCustodyPort, ManagedRuntimePort
{
    public const string WITNESS_KIND = 'SYNTHETIC_AGENTOOLS_CHATOM_P08_WITNESS';

    /** @var array<string, array{agent_code: string, actor_id: string, executor_epoch: int, profile_digest: string, consent_ref: string}> */
    private array $bindings = [];

    /** @var array<string, array{stage: string, certainty: string, request_hash: string, response_text: ?string, reservation_action: string, reason: ?string, fenced_epoch: int}> */
    private array $outcomes = [];

    /** @var array<string, array{source_ref: string, source_revision: int, purpose: string, classification: string, closed: bool}> */
    private array $lineage = [];

    /** @var array<string, int> */
    private array $watermarks = [];

    /** @var array<string, bool> */
    private array $closedSessions = [];

    /** @var array<string, array{school_id: string, channel_ref: string, message_ref: string, actor_id: string, assistant_ref: string, source_watermark: int, request_hash: string, prompt_text: string, turn_ref: string, run_ref: string, session_ref: string, stage: string, reply_text: ?string, delivery_fence: ?string}> */
    private array $bridgeReceipts = [];

    /** @var array<string, bool> */
    private array $suppressedChannels = [];

    public function bindRuntime(
        string $schoolId,
        string $sessionId,
        string $agentCode,
        string $actorId,
        int $executorEpoch,
        string $profileDigest,
        string $consentRef,
    ): ManagedRuntimeBindingReceipt {
        $key = $schoolId.':'.$sessionId;
        $this->bindings[$key] = [
            'agent_code' => $agentCode,
            'actor_id' => $actorId,
            'executor_epoch' => $executorEpoch,
            'profile_digest' => $profileDigest,
            'consent_ref' => $consentRef,
        ];

        return new ManagedRuntimeBindingReceipt(
            schoolId: $schoolId,
            sessionId: $sessionId,
            agentCode: $agentCode,
            actorId: $actorId,
            executorEpoch: $executorEpoch,
            profileDigest: $profileDigest,
            consentRef: $consentRef,
            status: 'bound',
            laravelCompatible: true,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'laravel_major' => 13,
            ],
        );
    }

    public function advanceEpoch(
        string $schoolId,
        string $sessionId,
        int $previousEpoch,
        int $nextEpoch,
        string $reason = 'worker_reclaim',
    ): ManagedRuntimeBindingReceipt {
        $key = $schoolId.':'.$sessionId;
        $current = $this->bindings[$key] ?? [
            'agent_code' => 'tutor_chat_text',
            'actor_id' => 'actor-default',
            'executor_epoch' => $previousEpoch,
            'profile_digest' => 'digest-default',
            'consent_ref' => 'consent-default',
        ];

        if ($current['executor_epoch'] !== $previousEpoch) {
            return new ManagedRuntimeBindingReceipt(
                schoolId: $schoolId,
                sessionId: $sessionId,
                agentCode: $current['agent_code'],
                actorId: $current['actor_id'],
                executorEpoch: $current['executor_epoch'],
                profileDigest: $current['profile_digest'],
                consentRef: $current['consent_ref'],
                status: 'stale_epoch_rejected',
                laravelCompatible: true,
                reason: 'runtime.stale_epoch_fenced',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        $current['executor_epoch'] = $nextEpoch;
        $this->bindings[$key] = $current;

        return new ManagedRuntimeBindingReceipt(
            schoolId: $schoolId,
            sessionId: $sessionId,
            agentCode: $current['agent_code'],
            actorId: $current['actor_id'],
            executorEpoch: $nextEpoch,
            profileDigest: $current['profile_digest'],
            consentRef: $current['consent_ref'],
            status: 'fenced',
            laravelCompatible: true,
            reason: $reason,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'previous_epoch' => $previousEpoch,
            ],
        );
    }

    public function assertEpochCurrent(
        string $schoolId,
        string $sessionId,
        int $executorEpoch,
    ): bool {
        $key = $schoolId.':'.$sessionId;

        return isset($this->bindings[$key]) && $this->bindings[$key]['executor_epoch'] === $executorEpoch;
    }

    public function configureOutcome(
        string $invocationId,
        string $stage,
        string $certainty,
        string $requestHash,
        ?string $responseText = null,
        string $reservationAction = 'retain',
        ?string $reason = null,
        int $fencedEpoch = 1,
    ): void {
        $this->outcomes[$invocationId] = [
            'stage' => $stage,
            'certainty' => $certainty,
            'request_hash' => $requestHash,
            'response_text' => $responseText,
            'reservation_action' => $reservationAction,
            'reason' => $reason,
            'fenced_epoch' => $fencedEpoch,
        ];
    }

    public function recoverOutcome(
        string $schoolId,
        string $invocationId,
        string $runId,
        int $executorEpoch,
        string $requestHash,
    ): ManagedOutcomeRecoveryDecision {
        $configured = $this->outcomes[$invocationId] ?? [
            'stage' => 'in_flight',
            'certainty' => 'unknown',
            'request_hash' => $requestHash,
            'response_text' => null,
            'reservation_action' => 'retain',
            'reason' => 'runtime.outcome_unknown_no_blind_replay',
            'fenced_epoch' => $executorEpoch,
        ];

        if ($executorEpoch < $configured['fenced_epoch']) {
            return new ManagedOutcomeRecoveryDecision(
                invocationId: $invocationId,
                runId: $runId,
                executorEpoch: $executorEpoch,
                stage: 'fenced',
                certainty: 'unknown',
                action: 'reject_stale_worker',
                requestHash: $requestHash,
                responseText: null,
                reservationAction: 'retain',
                reason: 'runtime.stale_executor_epoch_fenced',
                metadata: [
                    'witness' => self::WITNESS_KIND,
                    'provider_replay' => false,
                ],
            );
        }

        if ($configured['request_hash'] !== $requestHash) {
            return new ManagedOutcomeRecoveryDecision(
                invocationId: $invocationId,
                runId: $runId,
                executorEpoch: $executorEpoch,
                stage: 'conflict',
                certainty: 'unknown',
                action: 'reject_hash_mismatch',
                requestHash: $requestHash,
                responseText: null,
                reservationAction: 'retain',
                reason: 'runtime.request_hash_mismatch',
                metadata: [
                    'witness' => self::WITNESS_KIND,
                    'provider_replay' => false,
                ],
            );
        }

        if ($configured['stage'] === 'complete' && $configured['certainty'] === 'actual') {
            return new ManagedOutcomeRecoveryDecision(
                invocationId: $invocationId,
                runId: $runId,
                executorEpoch: $executorEpoch,
                stage: 'complete',
                certainty: 'actual',
                action: 'finalize_captured',
                requestHash: $requestHash,
                responseText: $configured['response_text'] ?? 'Recovered deterministic output',
                reservationAction: 'capture',
                reason: $configured['reason'],
                metadata: [
                    'witness' => self::WITNESS_KIND,
                    'provider_replay' => false,
                ],
            );
        }

        if ($configured['stage'] === 'refused' && $configured['reservation_action'] === 'release') {
            return new ManagedOutcomeRecoveryDecision(
                invocationId: $invocationId,
                runId: $runId,
                executorEpoch: $executorEpoch,
                stage: 'refused',
                certainty: $configured['certainty'],
                action: 'release_proven_not_sent',
                requestHash: $requestHash,
                responseText: null,
                reservationAction: 'release',
                reason: $configured['reason'] ?? 'runtime.proven_not_sent',
                metadata: [
                    'witness' => self::WITNESS_KIND,
                    'provider_replay' => false,
                ],
            );
        }

        return new ManagedOutcomeRecoveryDecision(
            invocationId: $invocationId,
            runId: $runId,
            executorEpoch: $executorEpoch,
            stage: $configured['stage'],
            certainty: 'unknown',
            action: 'retain_pending_reconcile',
            requestHash: $requestHash,
            responseText: null,
            reservationAction: 'retain',
            reason: $configured['reason'] ?? 'runtime.outcome_unknown_no_blind_replay',
            metadata: [
                'witness' => self::WITNESS_KIND,
                'provider_replay' => false,
            ],
        );
    }

    public function verifyIncomingPackagePin(
        string $package,
        string $baselineRevision,
        string $candidateRevision,
    ): array {
        $changed = $baselineRevision !== $candidateRevision;

        return [
            'package' => $package,
            'baseline_revision' => $baselineRevision,
            'candidate_revision' => $candidateRevision,
            'changed' => $changed,
            'static_intake_reused' => ! $changed,
            'status' => $changed ? 'revalidated_changed_pin' : 'reused_unchanged_static_intake',
            'witness' => self::WITNESS_KIND,
        ];
    }

    public function registerLineageBeforeEncryption(
        string $schoolId,
        string $sessionId,
        string $payloadId,
        string $sourceRef,
        int $sourceRevision,
        string $purpose,
        string $classification,
    ): SourceCustodyDecision {
        $wmKey = $schoolId.':'.$sessionId.':'.$sourceRef;
        $currentWatermark = $this->watermarks[$wmKey] ?? 0;

        if ($sourceRevision < $currentWatermark) {
            return new SourceCustodyDecision(
                allowed: false,
                sourceRef: $sourceRef,
                sourceRevision: $sourceRevision,
                watermark: $currentWatermark,
                closed: true,
                payloadId: $payloadId,
                redacted: true,
                reason: 'custody.stale_source_revision_before_encrypt',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        $this->watermarks[$wmKey] = $sourceRevision;
        $this->lineage[$schoolId.':'.$sessionId.':'.$payloadId] = [
            'source_ref' => $sourceRef,
            'source_revision' => $sourceRevision,
            'purpose' => $purpose,
            'classification' => $classification,
            'closed' => false,
        ];

        return new SourceCustodyDecision(
            allowed: true,
            sourceRef: $sourceRef,
            sourceRevision: $sourceRevision,
            watermark: $sourceRevision,
            closed: false,
            payloadId: $payloadId,
            redacted: false,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'committed_before_encrypt' => true,
                'classification' => $classification,
            ],
        );
    }

    public function verifyDereferenceCustody(
        string $schoolId,
        string $sessionId,
        string $payloadId,
        string $viewerAccountId,
        string $purpose,
    ): SourceCustodyDecision {
        $key = $schoolId.':'.$sessionId.':'.$payloadId;
        $entry = $this->lineage[$key] ?? null;

        if ($entry === null) {
            return new SourceCustodyDecision(
                allowed: false,
                sourceRef: 'unknown',
                sourceRevision: 0,
                watermark: 0,
                closed: true,
                payloadId: $payloadId,
                redacted: true,
                reason: 'custody.missing_committed_lineage',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        $wmKey = $schoolId.':'.$sessionId.':'.$entry['source_ref'];
        $watermark = $this->watermarks[$wmKey] ?? $entry['source_revision'];
        $sessionClosed = $this->closedSessions[$schoolId.':'.$sessionId] ?? false;

        if ($entry['closed'] || $sessionClosed || $watermark > $entry['source_revision']) {
            return new SourceCustodyDecision(
                allowed: false,
                sourceRef: $entry['source_ref'],
                sourceRevision: $entry['source_revision'],
                watermark: $watermark,
                closed: true,
                payloadId: $payloadId,
                redacted: true,
                reason: 'custody.source_invalidated_or_tombstoned',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        return new SourceCustodyDecision(
            allowed: true,
            sourceRef: $entry['source_ref'],
            sourceRevision: $entry['source_revision'],
            watermark: $watermark,
            closed: false,
            payloadId: $payloadId,
            redacted: false,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'viewer' => $viewerAccountId,
                'purpose' => $purpose,
            ],
        );
    }

    public function invalidateSource(
        string $schoolId,
        string $sessionId,
        string $sourceRef,
        int $watermark,
        string $reason,
    ): SourceCustodyDecision {
        $wmKey = $schoolId.':'.$sessionId.':'.$sourceRef;
        $this->watermarks[$wmKey] = max($watermark, ($this->watermarks[$wmKey] ?? 0) + 1);
        $prefix = $schoolId.':'.$sessionId.':';
        $tombstoned = 0;

        foreach ($this->lineage as $k => &$entry) {
            if (str_starts_with($k, $prefix) && $entry['source_ref'] === $sourceRef && $entry['source_revision'] <= $watermark) {
                $entry['closed'] = true;
                $tombstoned++;
            }
        }
        unset($entry);

        if ($reason === 'session_closed' || $reason === 'consent_revoked') {
            $this->closedSessions[$schoolId.':'.$sessionId] = true;
        }

        return new SourceCustodyDecision(
            allowed: true,
            sourceRef: $sourceRef,
            sourceRevision: $watermark,
            watermark: $this->watermarks[$wmKey],
            closed: true,
            redacted: true,
            reason: $reason,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'tombstoned_payloads' => $tombstoned,
            ],
        );
    }

    public function suppressChannel(string $schoolId, string $channelRef): void
    {
        $this->suppressedChannels[$schoolId.':'.$channelRef] = true;
    }

    public function acceptIncomingReceipt(
        string $schoolId,
        string $channelRef,
        string $messageRef,
        string $actorId,
        string $assistantRef,
        int $sourceWatermark,
        string $idempotencyKey,
        string $requestHash,
        string $promptText,
    ): TranscriptBridgeReceipt {
        $key = $schoolId.':'.$idempotencyKey;
        $existing = $this->bridgeReceipts[$key] ?? null;

        if ($existing !== null) {
            if ($existing['request_hash'] !== $requestHash) {
                throw new DomainException('TRANSCRIPT_BRIDGE_IDEMPOTENCY_HASH_CONFLICT');
            }

            return new TranscriptBridgeReceipt(
                schoolId: $schoolId,
                channelRef: $existing['channel_ref'],
                messageRef: $existing['message_ref'],
                turnRef: $existing['turn_ref'],
                runRef: $existing['run_ref'],
                sessionRef: $existing['session_ref'],
                assistantRef: $existing['assistant_ref'],
                stage: $existing['stage'],
                replayed: true,
                disclosurePolicyRef: 'disclosure:'.$schoolId.':'.$channelRef,
                replyText: $existing['reply_text'],
                reservationId: 'res:'.$idempotencyKey,
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        $turnRef = 'turn:'.substr(hash('sha256', $key), 0, 12);
        $runRef = 'run:'.substr(hash('sha256', 'run:'.$key), 0, 12);
        $sessionRef = 'sess:'.substr(hash('sha256', $schoolId.':'.$channelRef), 0, 12);

        $this->bridgeReceipts[$key] = [
            'school_id' => $schoolId,
            'channel_ref' => $channelRef,
            'message_ref' => $messageRef,
            'actor_id' => $actorId,
            'assistant_ref' => $assistantRef,
            'source_watermark' => $sourceWatermark,
            'request_hash' => $requestHash,
            'prompt_text' => $promptText,
            'turn_ref' => $turnRef,
            'run_ref' => $runRef,
            'session_ref' => $sessionRef,
            'stage' => 'queued',
            'reply_text' => null,
            'delivery_fence' => null,
        ];

        return new TranscriptBridgeReceipt(
            schoolId: $schoolId,
            channelRef: $channelRef,
            messageRef: $messageRef,
            turnRef: $turnRef,
            runRef: $runRef,
            sessionRef: $sessionRef,
            assistantRef: $assistantRef,
            stage: 'queued',
            replayed: false,
            disclosurePolicyRef: 'disclosure:'.$schoolId.':'.$channelRef,
            reservationId: 'res:'.$idempotencyKey,
            metadata: ['witness' => self::WITNESS_KIND],
        );
    }

    public function advanceAndPrepareDelivery(
        string $schoolId,
        string $channelRef,
        string $messageRef,
        string $actorId,
        string $idempotencyKey,
    ): TranscriptBridgeReceipt {
        $key = $schoolId.':'.$idempotencyKey;
        $existing = $this->bridgeReceipts[$key] ?? null;

        if ($existing === null) {
            throw new DomainException('TRANSCRIPT_BRIDGE_RECEIPT_NOT_FOUND');
        }

        if ($this->suppressedChannels[$schoolId.':'.$channelRef] ?? false) {
            $this->bridgeReceipts[$key]['stage'] = 'suppressed';

            return new TranscriptBridgeReceipt(
                schoolId: $schoolId,
                channelRef: $channelRef,
                messageRef: $messageRef,
                turnRef: $existing['turn_ref'],
                runRef: $existing['run_ref'],
                sessionRef: $existing['session_ref'],
                assistantRef: $existing['assistant_ref'],
                stage: 'suppressed',
                replayed: false,
                disclosurePolicyRef: 'disclosure:'.$schoolId.':'.$channelRef,
                replyText: null,
                reservationId: 'res:'.$idempotencyKey,
                reason: 'transcript.consent_or_watermark_fenced',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        $replayed = in_array($existing['stage'], ['ready_for_delivery', 'delivered'], true);
        $replyText = $existing['reply_text'] ?? ('Assistant reply: '.$existing['prompt_text']);
        $this->bridgeReceipts[$key]['stage'] = $existing['stage'] === 'delivered' ? 'delivered' : 'ready_for_delivery';
        $this->bridgeReceipts[$key]['reply_text'] = $replyText;

        return new TranscriptBridgeReceipt(
            schoolId: $schoolId,
            channelRef: $channelRef,
            messageRef: $messageRef,
            turnRef: $existing['turn_ref'],
            runRef: $existing['run_ref'],
            sessionRef: $existing['session_ref'],
            assistantRef: $existing['assistant_ref'],
            stage: $this->bridgeReceipts[$key]['stage'],
            replayed: $replayed,
            disclosurePolicyRef: 'disclosure:'.$schoolId.':'.$channelRef,
            replyText: $replyText,
            reservationId: 'res:'.$idempotencyKey,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'delivery_fence' => 'fence:'.$idempotencyKey,
            ],
        );
    }

    public function reconcileDeliveryAck(
        string $schoolId,
        string $channelRef,
        string $messageRef,
        string $idempotencyKey,
        string $deliveryFence,
    ): TranscriptBridgeReceipt {
        $key = $schoolId.':'.$idempotencyKey;
        $existing = $this->bridgeReceipts[$key] ?? null;

        if ($existing === null) {
            throw new DomainException('TRANSCRIPT_BRIDGE_RECEIPT_NOT_FOUND');
        }

        if ($existing['delivery_fence'] !== null && $existing['delivery_fence'] !== $deliveryFence) {
            return new TranscriptBridgeReceipt(
                schoolId: $schoolId,
                channelRef: $channelRef,
                messageRef: $messageRef,
                turnRef: $existing['turn_ref'],
                runRef: $existing['run_ref'],
                sessionRef: $existing['session_ref'],
                assistantRef: $existing['assistant_ref'],
                stage: 'fenced_conflict',
                replayed: false,
                disclosurePolicyRef: 'disclosure:'.$schoolId.':'.$channelRef,
                replyText: $existing['reply_text'],
                reservationId: 'res:'.$idempotencyKey,
                reason: 'transcript.delivery_fence_mismatch',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        $replayed = $existing['stage'] === 'delivered';
        $this->bridgeReceipts[$key]['stage'] = 'delivered';
        $this->bridgeReceipts[$key]['delivery_fence'] = $deliveryFence;

        return new TranscriptBridgeReceipt(
            schoolId: $schoolId,
            channelRef: $channelRef,
            messageRef: $messageRef,
            turnRef: $existing['turn_ref'],
            runRef: $existing['run_ref'],
            sessionRef: $existing['session_ref'],
            assistantRef: $existing['assistant_ref'],
            stage: 'delivered',
            replayed: $replayed,
            disclosurePolicyRef: 'disclosure:'.$schoolId.':'.$channelRef,
            replyText: $existing['reply_text'],
            reservationId: 'res:'.$idempotencyKey,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'delivery_fence' => $deliveryFence,
            ],
        );
    }
}
