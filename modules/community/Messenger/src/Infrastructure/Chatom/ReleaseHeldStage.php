<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Auth\Access\AuthorizationException;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\HeldMessageVerdict;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Support\HeldMessageIdentity;
use Messenger\Infrastructure\Persistence\HeldMessageStoreRepository;

/** Channel/held locks, native send/receipt and local release commit share the owning connection. */
final readonly class ReleaseHeldStage implements Stage
{
    public function __construct(private ChannelAccess $channels, private Authorizer $authorization,
        private Messages $messages, private HeldMessageStoreRepository $store) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        if (! $command instanceof ReleaseHeldCommand || ! $command->reviewer->equals($context->actor())) {
            throw new AuthorizationException('MESSENGER_RELEASE_SCOPE_INVALID');
        }

        if ($context->phase() === Phase::Authorize) {
            $this->authorization->authorize($command->reviewer, ChannelAction::DeleteAnyMessage, $command->channel, $context->space());
        } elseif ($context->phase() === Phase::Lock) {
            $context->put($this->channels->lock($context, $command->channel));
            $context->put(HeldMessage::query()->whereKey($command->heldId)->lockForUpdate()->firstOrFail());
        } elseif ($context->phase() === Phase::Reauthorize) {
            $this->channels->reauthorize($context, $context->get(LockedChannel::class),
                ChannelAction::DeleteAnyMessage, ChannelAccessIntent::Write);
            $held = $context->get(HeldMessage::class);
            HeldMessageIdentity::assertBound($held);

            if ($held->chatom_channel_ref !== $command->channel->value || $held->school_id !== $command->school
                || $command->prescreenId === null || $held->prescreen_id !== $command->prescreenId
                || ! hash_equals($held->source_hash ?? '', $command->sourceHash)
                || ! ChannelMeta::query()->where('chatom_channel_ref', $command->channel->value)->exists()
                || ! in_array($held->status, [HeldMessageStatus::Held, HeldMessageStatus::Released], true)
                || $held->verdict !== HeldMessageVerdict::QueueToHuman) {
                throw new AuthorizationException('MESSENGER_HELD_NOT_RELEASABLE');
            }
        } elseif ($context->phase() === Phase::Persist) {
            $held = $context->get(HeldMessage::class);

            if ($held->status === HeldMessageStatus::Released) {
                $context->markUnchanged();

                return;
            }
            // Human approval is of this stored original proposal. The immutable prescreen verdict stays held.
            // Native send independently checks the original sender's locked membership/grants.
            $result = $this->messages->send(new SendMessage($command->channel, ActorRef::of('account', $held->sender_id),
                FileReferenceDocument::make($held->body ?? '', FileReferenceDocument::normalize($held->attachments)),
                $context->space(), $held->client_message_id,
                contributions: $command->files === null ? [] : [ApprovedHeldFiles::KEY => [$command->files]]));
            $this->store->markReleased($held, $result->message->id->value, $command->reviewer->id);
        }
    }
}
