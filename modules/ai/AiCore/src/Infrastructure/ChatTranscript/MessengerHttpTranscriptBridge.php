<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\ChatTranscript;

use AgenTools\Schema\HashProfileVerifier;
use AiCore\Application\ChatTranscript\TranscriptAuthority;
use AiCore\Contracts\ChatTranscript\AssistantTranscriptBridgePort;
use AiCore\Contracts\ChatTranscript\TranscriptBridgeReceipt;
use AiCore\Contracts\Journey\TextLearningJourneyPort;
use AiCore\Contracts\Observations\HumanHandoffReceiverPort;
use AiCore\Infrastructure\Journey\DatabaseTextJourneyRecovery;
use AiCore\Infrastructure\Journey\DatabaseTextPilotAdmission;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Messenger owns visible messages. Return a fenced delivery to its caller, never post a second message. */
final readonly class MessengerHttpTranscriptBridge implements AssistantTranscriptBridgePort, HumanHandoffReceiverPort
{
    public function __construct(private DatabaseTextJourneyRecovery $journal, private HashProfileVerifier $hashes) {}

    public function acceptIncomingReceipt(string $schoolId, string $channelRef, string $messageRef, string $actorId,
        string $assistantRef, int $sourceWatermark, string $idempotencyKey, string $requestHash,
        string $promptText): TranscriptBridgeReceipt
    {
        $facts = app(TranscriptAuthority::class)->current($channelRef, $actorId, 'chatom.intake', null);
        $session = $facts['session_ref'];
        $profile = app(DatabaseTextPilotAdmission::class)->current($schoolId, $session, $actorId);
        if ($assistantRef !== $facts['assistant_ref'] || $profile['consent_ref'] !== $facts['consent_ref']
            || $profile['channel_ref'] !== $channelRef || $sourceWatermark < 1 || trim($promptText) === ''
            || trim($idempotencyKey) === '' || trim($requestHash) === '') {
            throw new DomainException('TRANSCRIPT_BRIDGE_INVALID_RECEIPT');
        }
        $key = ['inbox', $channelRef, $messageRef];
        $data = compact('channelRef', 'messageRef', 'actorId', 'assistantRef', 'sourceWatermark',
            'idempotencyKey', 'requestHash', 'promptText', 'session');
        $digest = $this->hashes->hashV1($schoolId, 'text.inbox', $data);
        $saved = $this->journal->latest($schoolId, $key);
        if ($saved !== null && $saved['digest'] !== $digest) {
            throw new DomainException('TRANSCRIPT_RECEIPT_CONFLICT');
        }
        if ($saved === null) {
            // Messenger watermarks can have gaps, while the lesson sequence is contiguous.
            $cursor = $this->journal->latest($schoolId, ['intake', $session]);
            if ($sourceWatermark <= ($cursor['watermark'] ?? 0)) {
                throw new DomainException('TRANSCRIPT_WATERMARK_FENCED');
            }
            $data += ['digest' => $digest, 'turn' => (string) Str::uuid(), 'run' => (string) Str::uuid(),
                'turnSequence' => ($cursor['sequence'] ?? 0) + 1];
            DB::transaction(function () use ($schoolId, $channelRef, $idempotencyKey, $key, $data): void {
                $this->journal->append($schoolId, ['intake', $data['session']],
                    ['watermark' => $data['sourceWatermark']], $data['turnSequence']);
                $this->journal->append($schoolId, ['inbox-key', $channelRef, $idempotencyKey], ['digest' => $data['digest']]);
                $this->journal->append($schoolId, $key, $data);
            });
        }

        return $this->receipt($schoolId, $saved ?? $data, 'accepted', $saved !== null);
    }

    public function advanceAndPrepareDelivery(string $schoolId, string $channelRef, string $messageRef,
        string $actorId, string $idempotencyKey): TranscriptBridgeReceipt
    {
        $row = $this->journal->latest($schoolId, ['inbox', $channelRef, $messageRef]);
        if ($row === null || $row['actorId'] !== $actorId || $row['idempotencyKey'] !== $idempotencyKey) {
            throw new DomainException('TRANSCRIPT_RECEIPT_CONFLICT');
        }
        $session = $row['session'];
        if (($this->journal->latest($schoolId, ['withdrawn', $session, $messageRef])['watermark'] ?? 0) >= $row['sourceWatermark']) {
            return $this->receipt($schoolId, $row, 'suppressed', false);
        }
        $p = app(DatabaseTextPilotAdmission::class)->current($schoolId, $session, $actorId);
        if ($row['assistantRef'] !== config('aicore.chatom.assistant_ref')) {
            throw new DomainException('TRANSCRIPT_ASSISTANT_CHANGED');
        }
        $key = ['delivery', $channelRef, $messageRef];
        $delivery = $this->journal->latest($schoolId, $key);
        if (($delivery['stage'] ?? null) === 'delivered') {
            return $this->receipt($schoolId, $row, 'delivered', true);
        }
        $journey = app(TextLearningJourneyPort::class);
        $turn = $journey->executeStudentTurn($schoolId, $session, $actorId, $channelRef, $messageRef, $row['run'],
            $row['turnSequence'], $row['promptText'], $p['profile_digest'], $p['material_digest'], $p['consent_ref'], $p['deployment_id']);
        if ($turn->stage !== 'turn_completed' || $turn->replyText === null) {
            return $this->receipt($schoolId, $row, 'suppressed', false);
        }
        if ($delivery === null) {
            $delivery = ['stage' => 'ready_for_delivery', 'fence' => Str::random(48)];
            $this->journal->append($schoolId, $key, $delivery);
        }

        return $this->receipt($schoolId, $row, 'ready_for_delivery', $turn->replayed, $turn->replyText,
            ['delivery_fence' => $delivery['fence'], 'delivery_id' => $turn->replyMessageRef]);
    }

    public function reconcileDeliveryAck(string $schoolId, string $channelRef, string $messageRef,
        string $idempotencyKey, string $deliveryFence): TranscriptBridgeReceipt
    {
        $row = $this->journal->latest($schoolId, ['inbox', $channelRef, $messageRef])
            ?? throw new DomainException('TRANSCRIPT_RECEIPT_UNKNOWN');
        $key = ['delivery', $channelRef, $messageRef];
        $delivery = $this->journal->latest($schoolId, $key);
        if ($row['idempotencyKey'] !== $idempotencyKey || $delivery === null || ! hash_equals($delivery['fence'], $deliveryFence)) {
            return $this->receipt($schoolId, $row, 'fenced_conflict', false);
        }
        $replay = $delivery['stage'] === 'delivered';
        if (! $replay) {
            $this->journal->append($schoolId, $key, ['stage' => 'delivered', 'fence' => $deliveryFence], 2);
        }

        return $this->receipt($schoolId, $row, 'delivered', $replay);
    }

    /** @param array<string,mixed> $row
     * @param  array<string,mixed>  $metadata
     */
    private function receipt(string $school, array $row, string $stage, bool $replayed,
        ?string $reply = null, array $metadata = []): TranscriptBridgeReceipt
    {
        return new TranscriptBridgeReceipt($school, $row['channelRef'], $row['messageRef'], $row['turn'], $row['run'],
            $row['session'], $row['assistantRef'], $stage, $replayed, TranscriptAuthority::DISCLOSURE, $reply, metadata: $metadata);
    }

    public function submitHandoff(string $handoffKey, string $sessionId, string $contextKind, ?string $schoolId,
        string $recipientId, string $purpose, array $summary, string $confirmationDigest): array
    {
        if ($contextKind !== 'school' || $schoolId !== $this->journal->school() || trim($confirmationDigest) === ''
            || trim($recipientId) === '' || trim($handoffKey) === '') {
            return ['outcome' => 'rejected', 'receipt_id' => null, 'reason' => 'invalid_scope'];
        }
        $key = ['handoff', $handoffKey];
        $body = compact('sessionId', 'recipientId', 'purpose', 'summary', 'confirmationDigest');
        $digest = $this->hashes->hashV1($schoolId, 'text.handoff', $body);
        $prior = $this->journal->latest($schoolId, $key);
        if ($prior === null) {
            $prior = ['state' => 'receiver_persisted', 'receipt_id' => (string) Str::uuid(), 'digest' => $digest];
            $this->journal->append($schoolId, $key, $prior + $body);
        }
        if ($prior['state'] !== 'receiver_persisted' || $prior['digest'] !== $digest) {
            return ['outcome' => 'rejected', 'receipt_id' => null, 'reason' => 'handoff_conflict'];
        }

        return ['outcome' => 'receiver_persisted', 'receipt_id' => $prior['receipt_id'], 'reason' => null];
    }

    public function queryHandoffStatus(string $handoffKey): array
    {
        $prior = $this->journal->latest($this->journal->school(), ['handoff', $handoffKey]);

        return ['state' => $prior['state'] ?? 'absent', 'receipt_id' => $prior['receipt_id'] ?? null];
    }

    public function withdrawHandoff(string $handoffKey, string $reason): array
    {
        $prior = $this->queryHandoffStatus($handoffKey);
        if ($prior['state'] === 'receiver_persisted') {
            $this->journal->append($this->journal->school(), ['handoff', $handoffKey],
                ['state' => 'withdrawn', 'receipt_id' => $prior['receipt_id'], 'reason' => $reason], 2);
        }

        return ['withdrawn' => $prior['receipt_id'] !== null, 'receipt_id' => $prior['receipt_id']];
    }
}
