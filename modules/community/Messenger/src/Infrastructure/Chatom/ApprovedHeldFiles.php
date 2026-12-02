<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Messages\Contracts\MessageContentData;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Files\FileReferenceVisibility;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Support\HeldMessageIdentity;

/** Programmatic approval of one stored proposal; no client deserializer or durable grant cache. */
final readonly class ApprovedHeldFiles
{
    public const string KEY = 'edufy.files.held';

    private function __construct(private string $heldId, private string $sourceHash, private string $documentHash,
        private string $reviewer, private string $sender, private string $channel, private string $space) {}

    public static function approve(HeldMessage $held, ActorRef $reviewer, SpaceId $space): ?self
    {
        HeldMessageIdentity::assertBound($held);
        $attachments = FileReferenceDocument::normalize($held->attachments);

        if ($attachments === []) {
            return null;
        }

        if (DB::transactionLevel() !== 0 || ! app(ChatomHostAccess::class)->actor()->equals($reviewer)) {
            throw new AuthorizationException('MESSENGER_FILE_APPROVAL_INVALID');
        }
        app(Authorizer::class)->authorize($reviewer, ChannelAction::DeleteAnyMessage, ChannelId::from($held->chatom_channel_ref), $space);
        $ids = array_column($attachments, 'file_id');
        $grants = app(FileReferenceVisibility::class)->visible(accountId: $reviewer->id, fileIds: $ids);
        foreach ($ids as $id) {
            if (($grants[$id] ?? false) !== true) {
                throw new AuthorizationException('MESSENGER_FILE_UNAVAILABLE');
            }
        }

        return new self($held->id, $held->source_hash ?? '',
            hash('sha256', json_encode(FileReferenceDocument::make($held->body ?? '', $attachments)->toArray(), JSON_THROW_ON_ERROR)),
            $reviewer->id, $held->sender_id, $held->chatom_channel_ref, $space->value);
    }

    public function assertFor(OperationContext $context, MessageContentData&MessagePipeData $command): void
    {
        if (DB::transactionLevel() === 0) {
            throw new AuthorizationException('MESSENGER_FILE_APPROVAL_INVALID');
        }
        $held = HeldMessage::query()->whereKey($this->heldId)->lockForUpdate()->first();

        if (! $held instanceof HeldMessage || $held->status !== HeldMessageStatus::Held
            || $held->sender_id !== $this->sender || $held->chatom_channel_ref !== $this->channel
            || ! hash_equals($this->sourceHash, $held->source_hash ?? '')
            || $context->space()->value !== $this->space || $context->actor()->type !== 'account'
            || $context->actor()->id !== $this->sender || $command->channelId() !== $this->channel
            || ! hash_equals($this->documentHash, hash('sha256', json_encode($command->content()?->toArray(), JSON_THROW_ON_ERROR)))) {
            throw new AuthorizationException('MESSENGER_FILE_APPROVAL_INVALID');
        }
        HeldMessageIdentity::assertBound($held);
        app(Authorizer::class)->authorize(ActorRef::of(type: 'account', id: $this->reviewer),
            ChannelAction::DeleteAnyMessage, ChannelId::from($this->channel), $context->space());
    }

    public function __debugInfo(): array
    {
        return ['kind' => 'approved_held_files'];
    }
}
