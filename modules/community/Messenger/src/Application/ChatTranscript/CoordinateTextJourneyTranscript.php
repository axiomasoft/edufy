<?php

declare(strict_types=1);

namespace Messenger\Application\ChatTranscript;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\TextJourneyTranscriptPort;
use Messenger\Contracts\TextJourneyTranscriptReceipt;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Infrastructure\Chatom\HeldMessageIdentity;

/**
 * Coordinates the Messenger-owned transcript turn history, idempotent student message intake,
 * and prescreened assistant reply delivery for the end-to-end text learning journey (I32).
 */
final readonly class CoordinateTextJourneyTranscript
{
    public function __construct(
        private TextJourneyTranscriptPort $transcript,
        private TenantContext $tenant,
        private PrescreenGate $prescreen,
    ) {}

    public function recordStudentTurn(
        string $schoolId,
        MessengerChannelRef $channel,
        MessengerMessageRef $message,
        string $learnerId,
        string $sessionId,
        int $turnSequence,
        string $body,
        string $operationId,
    ): TextJourneyTranscriptReceipt {
        if (! $this->outsideLocalTransaction()) {
            throw new LogicException('MESSENGER_TEXT_JOURNEY_REQUIRES_NO_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
        $this->assertBoundChannel($schoolId, $channel, $learnerId, $sessionId);

        return $this->transcript->appendStudentTurnMessage(
            schoolId: $schoolId,
            channel: $channel,
            message: $message,
            learnerId: $learnerId,
            sessionId: $sessionId,
            turnSequence: $turnSequence,
            body: $body,
            operationId: $operationId,
        );
    }

    public function recordAssistantReply(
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
        if (! $this->outsideLocalTransaction()) {
            throw new LogicException('MESSENGER_TEXT_JOURNEY_REQUIRES_NO_TRANSACTION');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
        $binding = $this->assertBoundChannel($schoolId, $channel, $learnerId, $sessionId);
        if (($binding['assistant_ref'] ?? null) !== $assistantRef) {
            throw new AuthorizationException('MESSENGER_TEXT_JOURNEY_ASSISTANT_MISMATCH');
        }

        $decision = $this->prescreen->screen([
            'subject_type' => 'message',
            'request_id' => HeldMessageIdentity::request($schoolId, $channel->ref, $assistantRef, $deliveryFence, $replyBody),
            'school_id' => $schoolId,
            'body' => $replyBody,
            'surface' => 'school_messenger',
            'minor_surface' => true,
        ]);

        if (($decision['state'] ?? null) !== 'published' || ($decision['published_body'] ?? $replyBody) !== $replyBody) {
            throw new AuthorizationException('MESSENGER_TEXT_JOURNEY_PRESCREEN_REJECTED');
        }

        return $this->transcript->appendAssistantTurnReply(
            schoolId: $schoolId,
            channel: $channel,
            sourceMessage: $sourceMessage,
            learnerId: $learnerId,
            assistantRef: $assistantRef,
            sessionId: $sessionId,
            turnSequence: $turnSequence,
            replyBody: $replyBody,
            deliveryFence: $deliveryFence,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function readHistory(
        string $schoolId,
        MessengerChannelRef $channel,
        string $learnerId,
        string $sessionId,
        ?int $afterTurnSequence = null,
    ): array {
        TenantKey::assertColumn($this->tenant, $schoolId);
        $this->assertBoundChannel($schoolId, $channel, $learnerId, $sessionId);

        return $this->transcript->readTurnHistory(
            schoolId: $schoolId,
            channel: $channel,
            learnerId: $learnerId,
            sessionId: $sessionId,
            afterTurnSequence: $afterTurnSequence,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function assertBoundChannel(string $schoolId, MessengerChannelRef $channel, string $learnerId, string $sessionId): array
    {
        $meta = ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->first();
        if (! $meta instanceof ChannelMeta || $meta->school_id !== $schoolId || ! is_array($meta->agentools_binding)) {
            throw new AuthorizationException('MESSENGER_TEXT_JOURNEY_BINDING_REQUIRED');
        }
        $binding = $meta->agentools_binding;
        if (($binding['tenant'] ?? null) !== 'school:'.$schoolId
            || ($binding['channel_ref'] ?? null) !== $channel->ref
            || ($binding['subject_ref'] ?? null) !== $learnerId
            || (($binding['session_ref'] ?? null) !== null && $binding['session_ref'] !== $sessionId)) {
            throw new AuthorizationException('MESSENGER_TEXT_JOURNEY_BINDING_MISMATCH');
        }

        return $binding;
    }

    private function outsideLocalTransaction(): bool
    {
        $threshold = 0;
        if (app()->bound('edufy.wire.transaction_baseline')) {
            $baseline = app('edufy.wire.transaction_baseline');
            $connection = DB::getDefaultConnection();
            if (is_array($baseline) && is_int($baseline[$connection] ?? null)) {
                $threshold = $baseline[$connection];
            }
        }

        return DB::transactionLevel() === $threshold;
    }
}
