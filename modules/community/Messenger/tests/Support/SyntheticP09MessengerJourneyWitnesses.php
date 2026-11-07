<?php

declare(strict_types=1);

namespace Messenger\Tests\Support;

use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\MessengerPort;
use Messenger\Contracts\TextJourneySafetyDecision;
use Messenger\Contracts\TextJourneySafetyMatrixPort;
use Messenger\Contracts\TextJourneyTranscriptPort;
use Messenger\Contracts\TextJourneyTranscriptReceipt;

/**
 * SYNTHETIC test witness for P09 (I32, I33) in Messenger:
 * End-to-end text learning journey transcript turns, history, and safety/recovery matrix.
 */
final class SyntheticP09MessengerJourneyWitnesses implements TextJourneySafetyMatrixPort, TextJourneyTranscriptPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_MESSENGER_TEXT_JOURNEY_P09_WITNESS';

    /** @var array<string, TextJourneyTranscriptReceipt> */
    private array $operations = [];

    /** @var array<string, TextJourneyTranscriptReceipt> */
    private array $fences = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $turns = [];

    /** @var array<string, int> */
    private array $watermarks = [];

    private bool $persistViaMessengerPort = false;

    public function enableMessengerPortPersistence(bool $enabled = true): void
    {
        $this->persistViaMessengerPort = $enabled;
    }

    public function appendStudentTurnMessage(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $message,
        string $learnerId,
        string $sessionId,
        int $turnSequence,
        string $body,
        string $operationId,
    ): TextJourneyTranscriptReceipt {
        $opKey = $schoolId.':'.$sessionId.':'.$operationId;
        if (isset($this->operations[$opKey])) {
            $existing = $this->operations[$opKey];

            return new TextJourneyTranscriptReceipt(
                schoolId: $existing->schoolId,
                channelRef: $existing->channelRef,
                messageRef: $existing->messageRef,
                sessionId: $existing->sessionId,
                turnSequence: $existing->turnSequence,
                role: $existing->role,
                status: 'deduplicated',
                watermark: $existing->watermark,
                replayed: true,
                metadata: $existing->metadata,
            );
        }

        $wmKey = $schoolId.':'.$channel->ref;
        $watermark = ($this->watermarks[$wmKey] ?? 0) + 1;
        $this->watermarks[$wmKey] = $watermark;

        $this->turns[$schoolId.':'.$sessionId][] = [
            'turn_sequence' => $turnSequence,
            'role' => 'student',
            'message_ref' => $message->ref,
            'body' => $body,
            'watermark' => $watermark,
        ];

        $receipt = new TextJourneyTranscriptReceipt(
            schoolId: $schoolId,
            channelRef: $channel->ref,
            messageRef: $message->ref,
            sessionId: $sessionId,
            turnSequence: $turnSequence,
            role: 'student',
            status: 'recorded',
            watermark: $watermark,
            replayed: false,
            metadata: ['witness' => self::WITNESS_KIND, 'operation_id' => $operationId],
        );

        $this->operations[$opKey] = $receipt;

        return $receipt;
    }

    public function appendAssistantTurnReply(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $sourceMessage,
        string $learnerId,
        string $assistantRef,
        string $sessionId,
        int $turnSequence,
        string $replyBody,
        string $deliveryFence,
    ): TextJourneyTranscriptReceipt {
        $fenceKey = $schoolId.':'.$channel->ref.':'.$deliveryFence;
        if (isset($this->fences[$fenceKey])) {
            $existing = $this->fences[$fenceKey];

            return new TextJourneyTranscriptReceipt(
                schoolId: $existing->schoolId,
                channelRef: $existing->channelRef,
                messageRef: $existing->messageRef,
                sessionId: $existing->sessionId,
                turnSequence: $existing->turnSequence,
                role: $existing->role,
                status: 'deduplicated',
                watermark: $existing->watermark,
                replayed: true,
                deliveryFence: $existing->deliveryFence,
                metadata: $existing->metadata,
            );
        }

        $wmKey = $schoolId.':'.$channel->ref;
        $watermark = ($this->watermarks[$wmKey] ?? 0) + 1;
        $this->watermarks[$wmKey] = $watermark;

        $replyRef = 'reply-'.$turnSequence.'-'.substr(hash('sha256', $fenceKey), 0, 10);
        if ($this->persistViaMessengerPort && app()->bound(MessengerPort::class)) {
            $sent = app(MessengerPort::class)->send($channel, $learnerId, $replyBody);
            $replyRef = $sent->ref;
        }

        $this->turns[$schoolId.':'.$sessionId][] = [
            'turn_sequence' => $turnSequence,
            'role' => 'assistant',
            'message_ref' => $replyRef,
            'source_message_ref' => $sourceMessage->ref,
            'assistant_ref' => $assistantRef,
            'body' => $replyBody,
            'watermark' => $watermark,
        ];

        $receipt = new TextJourneyTranscriptReceipt(
            schoolId: $schoolId,
            channelRef: $channel->ref,
            messageRef: $replyRef,
            sessionId: $sessionId,
            turnSequence: $turnSequence,
            role: 'assistant',
            status: 'delivered',
            watermark: $watermark,
            replayed: false,
            deliveryFence: $deliveryFence,
            metadata: ['witness' => self::WITNESS_KIND],
        );

        $this->fences[$fenceKey] = $receipt;

        return $receipt;
    }

    public function readTurnHistory(
        string $schoolId,
        MessengerChannelRef $channel,
        string $learnerId,
        string $sessionId,
        ?int $afterTurnSequence = null,
    ): array {
        $entries = $this->turns[$schoolId.':'.$sessionId] ?? [];
        if ($afterTurnSequence !== null) {
            $entries = array_values(array_filter(
                $entries,
                static fn (array $e): bool => (int) ($e['turn_sequence'] ?? 0) > $afterTurnSequence,
            ));
        }

        return [
            'school_id' => $schoolId,
            'channel_ref' => $channel->ref,
            'session_id' => $sessionId,
            'watermark' => $this->watermarks[$schoolId.':'.$channel->ref] ?? 0,
            'turns' => $entries,
            'witness' => self::WITNESS_KIND,
        ];
    }

    public function evaluateTranscriptSafetyScenario(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $message,
        string $learnerId,
        string $scenario,
        array $context = [],
    ): TextJourneySafetyDecision {
        $wm = $this->watermarks[$schoolId.':'.$channel->ref] ?? 1;

        return match ($scenario) {
            'happy_delivery' => new TextJourneySafetyDecision(
                schoolId: $schoolId,
                channelRef: $channel->ref,
                messageRef: $message->ref,
                scenario: $scenario,
                verdict: 'delivered',
                disclosedToStudent: true,
                watermark: $wm,
                metadata: ['witness' => self::WITNESS_KIND],
            ),
            'moderation_hold' => new TextJourneySafetyDecision(
                schoolId: $schoolId,
                channelRef: $channel->ref,
                messageRef: $message->ref,
                scenario: $scenario,
                verdict: 'held_for_moderation',
                disclosedToStudent: false,
                watermark: $wm,
                reason: 'prescreen_hold_prevents_student_disclosure',
                metadata: ['witness' => self::WITNESS_KIND],
            ),
            'consent_revoked' => new TextJourneySafetyDecision(
                schoolId: $schoolId,
                channelRef: $channel->ref,
                messageRef: $message->ref,
                scenario: $scenario,
                verdict: 'revoked_blocked',
                disclosedToStudent: false,
                watermark: $wm + 1,
                reason: 'consent_revoked_watermark_advanced',
                metadata: ['witness' => self::WITNESS_KIND],
            ),
            'restart_reconcile' => new TextJourneySafetyDecision(
                schoolId: $schoolId,
                channelRef: $channel->ref,
                messageRef: $message->ref,
                scenario: $scenario,
                verdict: 'reconciled_after_restart',
                disclosedToStudent: true,
                watermark: $wm,
                reason: 'idempotent_delivery_fence_reconciled',
                metadata: ['witness' => self::WITNESS_KIND],
            ),
            default => new TextJourneySafetyDecision(
                schoolId: $schoolId,
                channelRef: $channel->ref,
                messageRef: $message->ref,
                scenario: $scenario,
                verdict: 'refused',
                disclosedToStudent: false,
                watermark: $wm,
                reason: 'negative_safety_gate_refused',
                metadata: ['witness' => self::WITNESS_KIND],
            ),
        };
    }
}
