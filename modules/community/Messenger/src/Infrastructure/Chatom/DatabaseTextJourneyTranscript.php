<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Spaces\Data\SpaceId;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\TextJourneyTranscriptPort;
use Messenger\Contracts\TextJourneyTranscriptReceipt;
use Messenger\Domain\Models\ChannelMeta;

/** Chatom owns message IDs, replay receipts, visibility and the PostgreSQL stream. */
final readonly class DatabaseTextJourneyTranscript implements TextJourneyTranscriptPort
{
    public function __construct(
        private TenantContext $tenant,
        private TranscriptChannelAccess $access,
        private Messages $messages,
        private ViewerMessageReader $viewer,
    ) {}

    private function authorize(string $school, string $channel, string $learner, string $session, string $purpose): string
    {
        TenantKey::assertColumn($this->tenant, $school);
        $meta = ChannelMeta::query()->where('chatom_channel_ref', $channel)->firstOrFail();
        $assistant = $meta->agentools_binding['assistant_ref'] ?? null;
        if (! is_string($assistant) || $assistant === '' || $session !== 'edufy:chatom:channel:'.$channel) {
            throw new DomainException('MESSENGER_TRANSCRIPT_BINDING_REQUIRED');
        }
        $this->access->current($channel, $learner, $assistant, $purpose);

        return $assistant;
    }

    public function appendStudentTurnMessage(string $schoolId, MessengerChannelRef $channel, MessengerMessageRef $message,
        string $learnerId, string $sessionId, int $turnSequence, string $body, string $operationId): TextJourneyTranscriptReceipt
    {
        $this->authorize($schoolId, $channel->ref, $learnerId, $sessionId, 'intake');

        return $this->send($schoolId, $channel->ref, $sessionId, $turnSequence, ActorRef::of('account', $learnerId),
            $body, $operationId, $message->ref);
    }

    public function appendAssistantTurnReply(string $schoolId, MessengerChannelRef $channel, MessengerMessageRef $sourceMessage,
        string $learnerId, string $assistantRef, string $sessionId, int $turnSequence, string $replyBody,
        string $deliveryFence): TextJourneyTranscriptReceipt
    {
        if ($this->authorize($schoolId, $channel->ref, $learnerId, $sessionId, 'delivery') !== $assistantRef) {
            throw new DomainException('MESSENGER_TRANSCRIPT_ASSISTANT_CHANGED');
        }
        $history = $this->readTurnHistory($schoolId, $channel, $learnerId, $sessionId, $turnSequence - 1);
        $source = $history['turns'][0] ?? null;
        if (($source['turn_sequence'] ?? null) !== $turnSequence || $source['message_ref'] !== $sourceMessage->ref) {
            throw new DomainException('MESSENGER_TRANSCRIPT_SOURCE_UNAVAILABLE');
        }

        return $this->send($schoolId, $channel->ref, $sessionId, $turnSequence, ActorRef::of('agentools', $assistantRef),
            $replyBody, $deliveryFence, $sourceMessage->ref, true);
    }

    private function send(string $school, string $channel, string $session, int $sequence, ActorRef $actor,
        string $text, string $key, string $source, bool $reply = false): TextJourneyTranscriptReceipt
    {
        if ($sequence < 1 || trim($text) === '' || $key === '' || $source === '') {
            throw new DomainException('MESSENGER_TRANSCRIPT_INVALID_TURN');
        }
        $role = $reply ? 'assistant' : 'student';
        $result = $this->messages->send(new SendMessage(ChannelId::from($channel), $actor,
            MessageDocument::fromPlainText($text), SpaceId::from('default'),
            clientMessageId: 'journey:'.hash('sha256', $session.':'.$role.':'.$key),
            replyTo: $reply ? MessageId::from($source) : null,
            extraData: ['journey_sequence' => $sequence, 'journey_source_hash' => hash('sha256', $source)]));
        $message = $result->message;
        if ($result->receipt->conflicts() || $message->status->isHiddenFromStream() || $message->body !== $text
            || $message->channel->value !== $channel || ! $message->sender->equals($actor)) {
            throw new DomainException('MESSENGER_TRANSCRIPT_CONFLICT');
        }

        return new TextJourneyTranscriptReceipt($school, $channel, $message->id->value, $session, $sequence,
            $role, 'persisted', $message->position, $result->receipt === ReceiptCode::Replayed, $reply ? $key : null);
    }

    public function readTurnHistory(string $schoolId, MessengerChannelRef $channel, string $learnerId, string $sessionId,
        ?int $afterTurnSequence = null): array
    {
        $assistant = $this->authorize($schoolId, $channel->ref, $learnerId, $sessionId, 'display');
        $viewer = ActorRef::of('account', $learnerId);
        $cursor = null;
        $watermark = 0;
        $turns = $replies = [];
        do {
            $page = $this->viewer->history(new ViewerMessageHistory(SpaceId::from('default'),
                ChannelId::from($channel->ref), $viewer, cursor: $cursor));
            foreach ($page->items as $message) {
                $seq = $message->extraData['journey_sequence'] ?? null;
                if (! is_int($seq) || $seq <= ($afterTurnSequence ?? 0) || $message->status->isHiddenFromStream()) {
                    continue;
                }
                $watermark = max($watermark, $message->position);
                if ($message->sender->equals($viewer)) {
                    if (isset($turns[$seq])) {
                        throw new DomainException('MESSENGER_TRANSCRIPT_DUPLICATE_TURN');
                    }
                    $turns[$seq] = ['turn_sequence' => $seq, 'message_ref' => $message->id->value, 'student_text' => $message->body];
                } elseif ($message->sender->equals(ActorRef::of('agentools', $assistant))) {
                    if (isset($replies[$seq])) {
                        throw new DomainException('MESSENGER_TRANSCRIPT_DUPLICATE_REPLY');
                    }
                    $replies[$seq] = $message;
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);
        foreach ($replies as $seq => $reply) {
            if (isset($turns[$seq]) && $turns[$seq]['message_ref'] === $reply->replyTo?->value) {
                $turns[$seq] += ['reply_message_ref' => $reply->id->value, 'reply_text' => $reply->body];
            }
        }
        ksort($turns);

        return ['school_id' => $schoolId, 'channel_ref' => $channel->ref, 'session_id' => $sessionId,
            'watermark' => $watermark, 'turns' => array_values($turns)];
    }
}
