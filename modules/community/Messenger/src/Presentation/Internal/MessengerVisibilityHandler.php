<?php

declare(strict_types=1);

namespace Messenger\Presentation\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Spaces\Data\SpaceId;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Infrastructure\Chatom\ChatomHostAccess;
use Messenger\Infrastructure\Chatom\TranscriptChannelAccess;
use Throwable;

/** Checks visibility of an exact message or transcript channel. */
final readonly class MessengerVisibilityHandler
{
    public const string OBJECT_TYPE = 'messenger_message';

    private const array VIEW_PURPOSES = ['downloads.authorize', 'has_attachment.has_attachment', 'attachments.status'];

    private const array WRITE_PURPOSES = ['attachments.prepare', 'attach_file.attach', 'replace_attachments.replace'];

    public function __construct(private TenantContext $tenant) {}

    public function check(OperationRequest $request): HandlerResult
    {
        $denied = new HandlerResult(['result' => ['visible' => false, 'revision' => 0]]);

        if ($request->caller->service === 'ai') {
            return $this->transcript($request, $denied);
        }
        $messageId = $request->payload['object_id'] ?? null;
        $accountId = $request->payload['account_id'] ?? null;
        $admin = $request->caller->service === 'admin';
        $purposes = $admin ? ['visibility.check'] : [...self::VIEW_PURPOSES, ...self::WRITE_PURPOSES];

        if (config('messenger.chatom.enabled') !== true || DB::transactionLevel() !== 0
            || (! $admin && $request->caller->service !== 'files') || $request->scope['owner'] !== 'community'
            || $request->scope['type'] !== 'school' || $request->scope['id'] === null
            || ($request->payload['object_type'] ?? null) !== self::OBJECT_TYPE || ! is_string($messageId) || ! is_string($accountId)
            || ! in_array($request->scope['purpose'], $purposes, true)) {
            return $denied;
        }

        if ($admin) {
            $principal = $request->actorCredential === null ? null
                : app(PrincipalDirectory::class)->validate($request->actorCredential, 'community');
            if (($principal['account_id'] ?? null) !== $accountId) {
                throw new WireException(ErrorCode::Forbidden);
            }
        }

        try {
            return $this->tenant->runFor(new TenantKey('school', $request->scope['id']), function () use ($request, $denied, $messageId, $accountId): HandlerResult {
                $space = SpaceId::from('default');
                $id = MessageId::from($messageId);
                $viewer = ActorRef::of(type: 'account', id: $accountId);
                $messages = app(MessageSnapshotReader::class);
                $message = $messages->find(space: $space, id: $id);

                if ($message === null || $message->status->isHiddenFromStream()) {
                    return $denied;
                }
                app(ChatomHostAccess::class)->viewer(new MessengerChannelRef($message->channel->value), $viewer->id);

                if (in_array($request->scope['purpose'], self::WRITE_PURPOSES, true)) {
                    if (! $message->sender->equals($viewer)) {
                        return $denied;
                    }
                    app(Authorizer::class)->authorize($viewer, ChannelAction::EditOwnMessage, $message->channel, $space);
                }
                $visibility = app(ViewerMessageReader::class)->visibilityOf(space: $space, viewer: $viewer,
                    references: [new MessageReferenceId(channel: $message->channel, message: $id)]);

                if (($visibility[$id->value] ?? null) !== MessageReadVisibility::Visible) {
                    return $denied;
                }
                // Recheck local state after remote Identity/School reads; no stale object revision is a grant.
                $current = $messages->find(space: $space, id: $id);

                if ($current === null || $current->revision !== $message->revision || $current->status->isHiddenFromStream()
                    || ! app(ChannelAccess::class)->view(space: $space, channel: $current->channel, actor: $viewer)) {
                    return $denied;
                }

                return new HandlerResult(['result' => ['visible' => true, 'revision' => $current->revision]]);
            });
        } catch (Throwable) {
            return $denied;
        }
    }

    private function transcript(OperationRequest $request, HandlerResult $denied): HandlerResult
    {
        $channel = $request->payload['object_id'] ?? null;
        $account = $request->payload['account_id'] ?? null;
        $assistant = $request->payload['assistant_ref'] ?? null;

        if (config('messenger.chatom.enabled') !== true || DB::transactionLevel() !== 0
            || $request->scope['owner'] !== 'community' || $request->scope['type'] !== 'school' || $request->scope['id'] === null
            || ($request->payload['object_type'] ?? null) !== 'messenger_channel' || ! is_string($channel)
            || ! is_string($account) || ! is_string($assistant)
            || ! in_array($request->scope['purpose'], ['chat_transcript.bind', 'chat_transcript.intake', 'chat_transcript.delivery', 'chat_transcript.display'], true)) {
            return $denied;
        }

        try {
            return $this->tenant->runFor(new TenantKey('school', $request->scope['id']), function () use ($request, $channel, $account, $assistant): HandlerResult {
                $revision = app(TranscriptChannelAccess::class)->current($channel, $account, $assistant,
                    substr($request->scope['purpose'], strlen('chat_transcript.')));

                return new HandlerResult(['result' => ['visible' => true, 'revision' => $revision]]);
            });
        } catch (Throwable) {
            return $denied;
        }
    }
}
