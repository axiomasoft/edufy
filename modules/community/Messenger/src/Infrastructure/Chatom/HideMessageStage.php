<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Messages\Contracts\MessageTransitionsV2;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\TransitionMessageStatus;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Auth\Access\AuthorizationException;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Infrastructure\Persistence\ModerationRecordStoreRepository;

/** The native operation owns locks/status/outbox; Messenger owns its moderation record in that transaction. */
final readonly class HideMessageStage implements Stage
{
    public function __construct(private ChannelAccess $channels,
        private Authorizer $authorization, private MessageTransitionsV2 $messages,
        private ModerationRecordStoreRepository $records) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        if (! $command instanceof HideMessageCommand || ! $command->actor->equals($context->actor())) {
            throw new AuthorizationException('MESSENGER_MODERATION_SCOPE_INVALID');
        }

        if ($context->phase() === Phase::Authorize) {
            $this->authorization->authorize($context->actor(), ChannelAction::DeleteAnyMessage, $command->channel, $context->space());
        } elseif ($context->phase() === Phase::Lock) {
            $locked = $this->channels->lock($context, $command->channel);
            $context->put($locked);
            $context->put($this->messages->lock($context, $locked, $command->message));
        } elseif ($context->phase() === Phase::Reauthorize) {
            $context->put($this->channels->reauthorize($context, $context->get(LockedChannel::class),
                ChannelAction::DeleteAnyMessage, ChannelAccessIntent::Write));

            // Fresh local tenant binding; no owner HTTP call under these locks.
            if (! ChannelMeta::query()->where('chatom_channel_ref', $command->channel->value)->exists()) {
                throw new AuthorizationException('MESSENGER_CHANNEL_UNAVAILABLE');
            }
        } elseif ($context->phase() === Phase::Persist) {
            $locked = $context->get(LockedMessage::class);

            if ($locked->snapshot->status === MessageStatus::Hidden) {
                $context->markUnchanged();

                return;
            }
            $result = $this->messages->transition($context, $context->get(AuthorizedChannel::class), $locked,
                new TransitionMessageStatus($command->message, $command->revision, MessageStatus::Hidden, 'host_moderator'));

            if (! $result->changed) {
                $context->markUnchanged();

                return;
            }
            $meta = ChannelMeta::query()->where('chatom_channel_ref', $command->channel->value)->firstOrFail();
            $this->records->hideByModerator($command->message->value, $context->actor()->id, $meta->school_id);
        }
    }
}
