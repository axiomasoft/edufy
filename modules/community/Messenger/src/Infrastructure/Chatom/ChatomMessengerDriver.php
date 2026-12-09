<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelSnapshot;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\ListMembers;
use Chatom\Members\Data\RemoveMember;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Enums\MessageHistoryOrder;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Contracts\Operations;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Messenger\Application\Ports\Files\FileReferenceVisibility;
use Messenger\Application\Ports\Holding\HeldMessagePublisher;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Application\Ports\Platform\ErasurePortResult;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerHistoryResult;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\HeldMessageVerdict;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Infrastructure\Chatom\Erasure\ChatomSubjectErasureOrchestrator;
use Messenger\Infrastructure\Clients\Moderation\HttpPrescreenGate;
use Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository;
use Messenger\Infrastructure\Persistence\HeldMessageStoreRepository;
use RuntimeException;

/** Owning headless adapter; the ordinary application stays disabled until explicitly composed. */
final class ChatomMessengerDriver implements HeldMessagePublisher, MessengerPort
{
    public function createChannel(ChannelKind $kind, ?string $schoolId, array $memberUserIds, ?string $title = null,
        ?string $classId = null, ?string $classSubjectId = null, ?string $clubId = null): MessengerChannelRef
    {
        $this->requireEnabled('create_channel');
        $actor = $this->host()->create($kind, $schoolId, $memberUserIds, $classId, $clubId);

        if ($classSubjectId !== null) {
            throw new CapabilityUnavailable('community.chatom.subject_binding', 'school', 'subject_binding_contract_pending');
        }

        if ($kind === ChannelKind::Direct) {
            if (count($memberUserIds) !== 2) {
                throw new AuthorizationException('MESSENGER_DIRECT_PAIR_REQUIRED');
            }

            return $this->direct($memberUserIds[0], $memberUserIds[1], $schoolId);
        }

        $this->assertWritableTargets($memberUserIds);

        return $this->persistChannel($kind, $schoolId, $memberUserIds, $actor, $title, $classId, $clubId);
    }

    public function direct(string $firstUserId, string $secondUserId, ?string $schoolId = null): MessengerChannelRef
    {
        $this->requireEnabled('direct');
        $members = [$firstUserId, $secondUserId];
        $actor = $this->host()->create(ChannelKind::Direct, $schoolId, $members, null, null);
        $this->assertWritableTargets($members);
        sort($members, SORT_STRING);
        // Native DM pair identity omits school in shared storage. This mapping is host metadata.
        $key = hash('sha256', json_encode(['v' => 1, 'school' => $schoolId, 'members' => $members], JSON_THROW_ON_ERROR));

        return app(SpaceTransactions::class)->run($this->space(), function () use ($key, $members, $schoolId, $actor): MessengerChannelRef {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['messenger:direct:'.$key]);
            $existing = ChannelMeta::query()->where('direct_key', $key)->first();

            if ($existing instanceof ChannelMeta) {
                if ($existing->school_id !== $schoolId) {
                    throw new AuthorizationException('MESSENGER_CHANNEL_UNAVAILABLE');
                }

                return new MessengerChannelRef($existing->chatom_channel_ref);
            }

            if (ChannelMeta::query()->where('kind', ChannelKind::Direct)->whereNull('direct_key')->exists()) {
                throw new CapabilityUnavailable('community.chatom.direct_reconciliation', 'community', 'legacy_direct_identity_pending');
            }

            return $this->persistChannel(ChannelKind::Direct, $schoolId, $members, $actor, null, null, null, $key);
        });
    }

    public function addMember(MessengerChannelRef $channelRef, string $userId, string $role = 'member'): void
    {
        $this->requireEnabled('add_member');
        $meta = $this->host()->channel($channelRef);

        if ($meta->kind === ChannelKind::Direct) {
            throw new AuthorizationException('MESSENGER_DIRECT_ROSTER_FROZEN');
        }
        $this->host()->admit($meta, $userId);
        $this->assertWritableTargets([$userId]);
        $roster = app(Members::class)->list(new ListMembers(ChannelId::from($channelRef->ref), $this->space(), limit: 51));
        $present = array_filter($roster->items, static fn ($member): bool => $member->actor->type === 'account' && $member->actor->id === $userId);

        if ($roster->hasMore() || (count($roster->items) >= 50 && $present === [])) {
            throw new AuthorizationException('MESSENGER_ROSTER_LIMIT');
        }
        app(Members::class)->add(new AddMember(ChannelId::from($channelRef->ref), ActorRef::of('account', $userId),
            MemberRole::from($role), $this->host()->actor(), $this->space()));
    }

    public function removeMember(MessengerChannelRef $channelRef, string $userId): void
    {
        $this->requireEnabled('remove_member');
        $meta = $this->host()->channel($channelRef);

        if ($meta->kind === ChannelKind::Direct) {
            throw new AuthorizationException('MESSENGER_DIRECT_ROSTER_FROZEN');
        }
        app(Members::class)->remove(new RemoveMember(ChannelId::from($channelRef->ref), ActorRef::of('account', $userId),
            $this->host()->actor(), $this->space()));
    }

    /** @param list<string> $mentionUserIds */
    public function send(MessengerChannelRef $channelRef, string $senderId, ?string $body = null, ?array $attachments = null,
        ?string $clientMessageId = null, array $mentionUserIds = []): MessengerMessageRef
    {
        $this->requireEnabled('send');
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('MESSENGER_SEND_REQUIRES_NO_TRANSACTION');
        }
        $meta = $this->host()->channel($channelRef);
        $actor = $this->host()->actor();

        if ($actor->id !== $senderId) {
            throw new AuthorizationException('MESSENGER_SENDER_MISMATCH');
        }
        $this->audience($meta, $channelRef);
        app(Authorizer::class)->authorize($actor, ChannelAction::SendMessage, ChannelId::from($channelRef->ref), $this->space());

        $attachments = FileReferenceDocument::normalize($attachments);
        if (! array_is_list($mentionUserIds)) {
            throw new NodePayloadException('mention_invalid_target');
        }
        foreach ($mentionUserIds as $mentionUserId) {
            if (! is_string($mentionUserId) || ! Str::isUuid($mentionUserId)) {
                throw new NodePayloadException('mention_invalid_target');
            }
        }

        if ($attachments !== []) {
            $fileIds = array_column($attachments, 'file_id');
            $grants = app(FileReferenceVisibility::class)->visible(accountId: $actor->id, fileIds: $fileIds);
            foreach ($fileIds as $id) {
                if (($grants[$id] ?? false) !== true) {
                    throw new MessageRejectedException(RejectionCode::AttachmentNotValidated);
                }
            }
        }
        $request = HeldMessageIdentity::request($meta->school_id, $channelRef->ref, $senderId, $clientMessageId, $body ?? '', $attachments);
        $key = HeldMessageIdentity::key($meta->school_id, $channelRef->ref, $senderId, $clientMessageId, $request);
        $held = app(HeldMessageStoreRepository::class)->existing($key, HeldMessageIdentity::fingerprint($key, $body ?? '', $attachments));

        if ($held !== null) {
            throw new MessageRejectedException(RejectionCode::BlockedContent);
        }
        $decision = app(PrescreenGate::class)->screen(['subject_type' => 'message',
            'request_id' => $request,
            'school_id' => $meta->school_id, 'body' => $body ?? '', 'surface' => 'school_messenger', 'minor_surface' => true]);

        if ($decision['state'] !== 'published') {
            $prescreen = $decision['case_id'] ?? null;

            if (! is_string($prescreen) || $prescreen === '') {
                throw new CapabilityUnavailable('community.chatom.held_identity', 'moderation', 'prescreen_identity_required');
            }

            try {
                app(HeldMessageStoreRepository::class)->capturePrescreen($channelRef->ref, $senderId, $body ?? '',
                    $clientMessageId, $meta->school_id, $request, $prescreen, $decision['state'] === 'rejected', $attachments);
            } catch (QueryException) {
                throw new RuntimeException('MESSENGER_HOLD_UNKNOWN');
            }

            throw new MessageRejectedException(RejectionCode::BlockedContent);
        }
        $published = $decision['published_body'] ?? $body ?? '';

        // Remote policy IO is outside SQL. Native send reauthorizes its locked roster.
        $this->host()->channel($channelRef);
        $this->audience($meta, $channelRef);

        if (! $this->host()->actor()->equals($actor)) {
            throw new AuthorizationException('MESSENGER_PRINCIPAL_CHANGED');
        }

        $document = FileReferenceDocument::make($published, $attachments);
        if ($mentionUserIds !== []) {
            $mentions = array_map(static fn (string $id): array => [
                'type' => 'mention', 'attrs' => ['actorType' => 'account', 'actorId' => strtolower($id)],
            ], $mentionUserIds);
            $document = new MessageDocument(schemaVersion: $document->schemaVersion, content: [
                ...$document->content, ['type' => 'paragraph', 'content' => $mentions],
            ]);
        }

        try {
            $result = app(Messages::class)->send(new SendMessage(ChannelId::from($channelRef->ref), $actor,
                $document, $this->space(), $clientMessageId));
        } catch (QueryException) {
            // SQL exceptions embed bindings. Never export a transcript through diagnostics;
            // a transport/commit phase cannot be inferred from the exception class alone.
            throw new RuntimeException('MESSENGER_SEND_UNKNOWN');
        }

        return new MessengerMessageRef($result->message->id->value);
    }

    public function releaseHeld(string $heldId): HeldMessage
    {
        $this->requireEnabled('release_held');

        if (DB::transactionLevel() !== 0) {
            throw new LogicException('MESSENGER_RELEASE_REQUIRES_NO_TRANSACTION');
        }
        $reviewer = $this->host()->actor();
        $held = HeldMessage::query()->findOrFail($heldId);
        HeldMessageIdentity::assertBound($held);

        if (! in_array($held->status, [HeldMessageStatus::Held, HeldMessageStatus::Released], true)
            || $held->verdict !== HeldMessageVerdict::QueueToHuman) {
            throw new AuthorizationException('MESSENGER_HELD_NOT_RELEASABLE');
        }
        $reference = new MessengerChannelRef($held->chatom_channel_ref);
        $meta = $this->host()->channel($reference);
        $this->audience($meta, $reference);
        $this->host()->connect($meta, $held->sender_id);
        $channel = ChannelId::from($reference->ref);
        app(Authorizer::class)->authorize($reviewer, ChannelAction::DeleteAnyMessage, $channel, $this->space());
        $prescreen = app(PrescreenGate::class);

        if (! $prescreen instanceof HttpPrescreenGate) {
            throw new CapabilityUnavailable('community.chatom.held_release', 'moderation', 'owning_prescreen_required');
        }
        $prescreen->assertCurrentHeld($held->prescreen_id ?? '', $meta->school_id);
        $files = ApprovedHeldFiles::approve($held, $reviewer, $this->space());

        if (! $this->host()->actor()->equals($reviewer)) {
            throw new AuthorizationException('MESSENGER_PRINCIPAL_CHANGED');
        }

        try {
            $result = app(Operations::class)->run(MessengerChatomPlugin::RELEASE, $this->space(), $reviewer,
                new ReleaseHeldCommand($held->id, $channel, $reviewer, $held->source_hash ?? '', $meta->school_id, $files,
                    prescreenId: $held->prescreen_id));
        } catch (QueryException) {
            throw new RuntimeException('MESSENGER_RELEASE_UNKNOWN');
        }

        return $result->fact(HeldMessage::class) ?? throw new LogicException('MESSENGER_RELEASE_RESULT_MISSING');
    }

    public function delete(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $scope): void
    {
        $this->requireEnabled('delete');
        $this->host()->channel($channelRef);
        $actor = $this->host()->actor();

        if (! app(ChannelAccess::class)->view($this->space(), ChannelId::from($channelRef->ref), $actor)) {
            throw new AuthorizationException('MESSENGER_CHANNEL_UNAVAILABLE');
        }
        $message = app(Messages::class)->find(new FindMessage(MessageId::from($messageRef->ref), $this->space()));

        if ($message->channel->value !== $channelRef->ref) {
            throw new AuthorizationException('MESSENGER_MESSAGE_SCOPE_MISMATCH');
        }
        app(Messages::class)->delete(new DeleteMessage($message->id, $actor, DeleteScope::from($scope), $message->revision, $this->space()));
    }

    public function hide(MessengerChannelRef $channelRef, MessengerMessageRef $messageRef, string $moderatorUserId): void
    {
        $this->requireEnabled('hide');
        $meta = $this->host()->channel($channelRef);

        if ($this->host()->actor()->id !== $moderatorUserId) {
            throw new AuthorizationException('MESSENGER_MODERATOR_MISMATCH');
        }
        $actor = $this->host()->actor();
        $channel = ChannelId::from($channelRef->ref);
        $this->audience($meta, $channelRef);
        app(Authorizer::class)->authorize($actor, ChannelAction::DeleteAnyMessage, $channel, $this->space());
        $message = app(Messages::class)->find(new FindMessage(MessageId::from($messageRef->ref), $this->space()));

        if ($message->channel->value !== $channelRef->ref) {
            throw new AuthorizationException('MESSENGER_MESSAGE_SCOPE_MISMATCH');
        }
        app(Operations::class)->run(MessengerChatomPlugin::HIDE, $this->space(), $actor,
            new HideMessageCommand($channel, $message->id, $message->revision, $actor));
    }

    public function history(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        $this->requireEnabled('history');

        return $this->readHistory($channelRef, $cursor, $limit, false);
    }

    public function reviewHistory(MessengerChannelRef $channelRef, ?string $cursor = null, int $limit = 50): MessengerHistoryResult
    {
        $this->requireEnabled('review_history');

        return $this->readHistory($channelRef, $cursor, $limit, true);
    }

    public function erase(string $subjectUserId, ?string $requestId = null, string $scopeKind = 'all_spaces'): ErasurePortResult
    {
        if (config('messenger.chatom.enabled') !== true) {
            return new ErasurePortResult(false, false, failureReason: 'chatom_adapter_unavailable:community.realtime.messenger_driver');
        }
        $tenant = app(ChatomTenantContext::class)->current();
        if ($requestId === null || ! app(TenantContext::class)->isPlatform() || $tenant?->value !== 'platform:installation') {
            return new ErasurePortResult(true, false, counts: [
                'spaces_scanned' => 0, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => 0,
            ], failureReason: $requestId === null ? 'erasure_request_required' : 'erasure_tenant_scope_required');
        }

        return app(ChatomSubjectErasureOrchestrator::class)->eraseSubject(
            $tenant->value, $requestId, $subjectUserId, $scopeKind,
        );
    }

    private function readHistory(MessengerChannelRef $channelRef, ?string $cursor, int $limit, bool $review): MessengerHistoryResult
    {
        $meta = $this->host()->channel($channelRef);
        $actor = $this->host()->actor();
        $channel = ChannelId::from($channelRef->ref);
        $this->audience($meta, $channelRef);

        if ($review) {
            app(Authorizer::class)->authorize($actor, ChannelAction::DeleteAnyMessage, $channel, $this->space());
        }
        $page = app(ViewerMessageReader::class)->history(new ViewerMessageHistory($this->space(), $channel, $actor,
            MessageHistoryOrder::PositionDescending, $cursor, $limit));
        $this->host()->channel($channelRef);
        $this->audience($meta, $channelRef);

        if (! $this->host()->actor()->equals($actor)
            || ! app(ChannelAccess::class)->view($this->space(), $channel, $actor)) {
            throw new AuthorizationException('MESSENGER_CHANNEL_UNAVAILABLE');
        }
        $instances = [];
        foreach ($page->items as $message) {
            if ($message->channel->value !== $channel->value) {
                continue;
            }
            foreach ($message->content->extensionNodes() as $attrs) {
                if (($attrs['ext'] ?? null) === FileReferenceCodec::SLUG && is_string($attrs['instanceId'] ?? null)) {
                    $instances[] = ['messageId' => $message->id->value, 'instanceId' => $attrs['instanceId'],
                        'space' => $this->space()->value, 'actorType' => $actor->type];
                }
            }
        }
        $fileState = [];

        if ($instances !== []) {
            $fileState = app(FileReferenceProjector::class)->projectForViewer(viewerId: $actor->id, instances: $instances);
            $this->host()->channel($channelRef);
            $this->audience($meta, $channelRef);
        }
        $messages = [];
        foreach ($page->items as $message) {
            if ($message->channel->value !== $channel->value) {
                continue;
            }
            if (! $review && $message->status->isHiddenFromStream()) {
                continue;
            }
            $row = ['ref' => $message->id->value, 'sender_id' => $message->sender->id, 'body' => $message->body,
                'position' => $message->position, 'revision' => $message->revision, 'moderation_hidden' => $message->status->isHiddenFromStream()];
            $files = [];
            foreach ($fileState[$message->id->value] ?? [] as $grant) {
                if (is_string($grant['file_id'] ?? null)) {
                    $files[] = ['file_id' => $grant['file_id']];
                }
            }

            if (isset($fileState[$message->id->value])) {
                $row['attachments'] = $files;
            }
            $messages[] = $row;
        }

        return new MessengerHistoryResult($messages, $page->nextCursor);
    }

    /** @param list<string> $members */
    private function persistChannel(ChannelKind $kind, ?string $school, array $members, ActorRef $actor, ?string $title,
        ?string $class, ?string $club, ?string $directKey = null): MessengerChannelRef
    {
        return app(SpaceTransactions::class)->run($this->space(), function () use ($kind, $school, $members, $actor, $title, $class, $club, $directKey): MessengerChannelRef {
            // Native Record runs before create() returns. Bind the owning metadata there,
            // so channel.created and its bootstrap member.added facts share this transaction.
            $channel = app(MessengerChannelCreation::class)->run(
                function (ChannelSnapshot $native, ActorRef $creator) use ($kind, $school, $actor, $class, $club, $directKey): ChannelMeta {
                    if (! $creator->equals($actor) || $native->space->value !== $this->space()->value
                        || $native->type !== HostChatomChannelTypeMapper::chatomTypeFor($kind)) {
                        throw new LogicException('MESSENGER_CHANNEL_CREATION_MISMATCH');
                    }
                    $meta = app(ChannelMetaStoreRepository::class)->create($native->id->value, $kind, $school, $class,
                        clubId: $club, provisionedBy: $actor->id);

                    if ($directKey !== null) {
                        $meta->forceFill(['direct_key' => $directKey])->save();
                    }

                    return $meta;
                },
                fn () => app(Channels::class)->create(new CreateChannel(HostChatomChannelTypeMapper::chatomTypeFor($kind), $actor,
                    $this->space(), title: $title, members: array_map(static fn (string $id): ActorRef => ActorRef::of('account', $id), $members))),
            );

            return new MessengerChannelRef($channel->id->value);
        });
    }

    /** @param list<string> $accounts */
    private function assertWritableTargets(array $accounts): void
    {
        $principals = app(PrincipalDirectory::class);

        if (! $principals instanceof HttpPrincipalDirectory) {
            throw new CapabilityUnavailable('community.chatom.member_admission', 'identity', 'owning_principals_required');
        }
        foreach ($accounts as $account) {
            $principals->assertWritableAccount($account);
        }
    }

    private function requireEnabled(string $operation): void
    {
        if (config('messenger.chatom.enabled') !== true) {
            throw new CapabilityUnavailable('community.chatom.messenger_driver.'.$operation, 'community', 'unavailable:community.realtime.messenger_driver');
        }
    }

    private function host(): ChatomHostAccess
    {
        if (config('messenger.chatom.enabled') !== true) {
            throw new CapabilityUnavailable('community.chatom.messenger_driver', 'community', 'unavailable:community.realtime.messenger_driver');
        }

        return app(ChatomHostAccess::class);
    }

    private function audience(ChannelMeta $meta, MessengerChannelRef $reference): void
    {
        $actor = $this->host()->actor();
        $channel = ChannelId::from($reference->ref);

        if (! app(ChannelAccess::class)->view($this->space(), $channel, $actor)) {
            throw new AuthorizationException('MESSENGER_CHANNEL_UNAVAILABLE');
        }
        $members = app(Members::class)->list(new ListMembers($channel, $this->space(), limit: 51));

        if ($members->hasMore() || count($members->items) > 50) {
            throw new AuthorizationException('MESSENGER_ROSTER_LIMIT');
        }
        foreach ($members->items as $member) {
            if ($this->host()->transcriptMember($meta, $reference, $actor, $member->actor)) {
                continue;
            }
            if ($member->actor->type !== 'account') {
                throw new CapabilityUnavailable('community.chatom.assistant_authority', 'ai', 'assistant_host_contract_pending');
            }

            if ($member->actor->id !== $actor->id) {
                $this->host()->connect($meta, $member->actor->id);
            }
        }
    }

    private function space(): SpaceId
    {
        $space = SpaceId::from('default');

        if (app(SpaceTransactions::class)->connection($space)->getName() !== DB::connection()->getName()) {
            throw new LogicException('MESSENGER_CONNECTION_MISMATCH');
        }

        return $space;
    }
}
