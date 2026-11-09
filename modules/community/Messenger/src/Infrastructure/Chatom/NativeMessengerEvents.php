<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Data\ChannelId;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\FindMember;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use DateTimeImmutable;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Messenger\Application\MessengerEvents;
use Messenger\Domain\Events\ChannelCreated;
use Messenger\Domain\Events\MemberAdded;
use Messenger\Domain\Events\MessageSent;
use Messenger\Domain\Models\ChannelMeta;
use RuntimeException;
use stdClass;

/** Local native fact -> owning event, inside the native transaction. No transport or second journal. */
final readonly class NativeMessengerEvents implements OutboxConsumer
{
    public const string KEY = 'edufy.messenger.events';

    public function __construct(private SpaceTransactions $transactions, private TenantContext $tenant,
        private MessageSnapshotReader $messages, private MessengerEvents $events,
        private ChannelSnapshotReader $channels, private Members $members, private MessengerChannelCreation $creation) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        if (! in_array($record->event, ['channel.created', 'member.added', 'message.created'], true)) {
            return false;
        }

        if ($this->transactions->connection($space->spaceId())->getName() !== DB::connection()->getName()
            || DB::transactionLevel() < 1) {
            throw new RuntimeException('MESSENGER_EVENT_CONNECTION_MISMATCH');
        }
        $channel = $record->payload['channel_id'] ?? null;
        $time = $record->payload['__time'] ?? null;
        $source = substr($record->eventId, strlen($record->event) + 1);

        if (! is_string($channel) || ! is_string($time) || $record->topic !== $channel
            || ! str_starts_with($record->eventId, $record->event.':')
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $source) !== 1) {
            throw new RuntimeException('MESSENGER_EVENT_SOURCE_INVALID');
        }
        $meta = ChannelMeta::query()->where('chatom_channel_ref', $channel)->first();

        if ($meta === null && $record->event === 'channel.created' && $this->creation->pending()) {
            $native = $this->channels->find($space->spaceId(), ChannelId::from($channel));
            $creator = $this->actor($record->payload['created_by'] ?? null);

            if ($native === null || $source !== $channel || ($record->payload['type'] ?? null) !== $native->type
                || ($record->payload['__resource_revision'] ?? null) !== $native->revision
                || ! $creator->equals($this->actor($record->payload['__actor'] ?? null))) {
                throw new RuntimeException('MESSENGER_EVENT_SOURCE_MISMATCH');
            }
            $meta = $this->creation->capture($native, $creator);
        }

        if ($meta === null) {
            // Native channels outside Messenger have their own owner; this contribution grants them none.
            return false;
        }
        $scope = $this->tenant->key();

        if ($meta->school_id !== $scope->storedId()) {
            throw new RuntimeException('MESSENGER_EVENT_TENANT_MISMATCH');
        }
        $candidate = match ($record->event) {
            'member.added' => $record->payload['member'] ?? null,
            'message.created' => $record->payload['sender'] ?? null,
            default => null,
        };
        if (is_array($candidate) && ($candidate['type'] ?? null) === 'agentools') {
            $binding = $meta->agentools_binding;
            if (config('messenger.chatom.text.enabled') !== true || ! is_array($binding)
                || ($binding['assistant_ref'] ?? null) !== ($candidate['id'] ?? null)) {
                throw new RuntimeException('MESSENGER_EVENT_SOURCE_MISMATCH');
            }

            // These owning events explicitly carry account UUIDs. Assistant facts remain in the native
            // outbox/platform delivery ledger; never forge an account event or create a second AI input route.
            return false;
        }
        [$class, $payload, $actor] = match ($record->event) {
            'channel.created' => $this->channel($space, $record, $meta, $source),
            'member.added' => $this->member($space, $record, $meta),
            default => $this->message($space, $record, $meta, $source),
        };
        // Keep the native UUID7 time prefix; scope/space/fact hashing supplies deterministic UUID7 suffix bits.
        $hex = substr(str_replace('-', '', $source), 0, 12).substr(hash('sha256', json_encode(
            [self::KEY, $scope->type, $scope->id, $space->getId(), $record->eventId], JSON_THROW_ON_ERROR)), 0, 20);
        $hex[12] = '7';
        $hex[16] = dechex((hexdec($hex[16]) & 3) | 8);
        $eventId = substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
        // The existing owning carrier stores timestampTz at second precision. Normalize before its first write.
        $occurred = new DateTimeImmutable((new DateTimeImmutable($time))->format('Y-m-d\TH:i:sP'));
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', [self::KEY.':'.$eventId]);

        if (! DB::table('carrier_outbox')->where('id', $eventId)->exists()) {
            $this->events->publish($class, $payload, $actor->id, $eventId, $occurred);
        }
        /** @var (stdClass&object{name: string, schema_version: int, owner_module: string, payload: string, actor_type: string, actor_id: string|null, origin_scope_type: string, origin_scope_id: string|null, occurred_at: string})|null $existing */
        $existing = DB::table('carrier_outbox')->where('id', $eventId)->first();

        if ($existing === null) {
            throw new RuntimeException('MESSENGER_EVENT_NOT_PERSISTED');
        }
        $stored = json_decode($existing->payload, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($stored)) {
            throw new RuntimeException('MESSENGER_EVENT_CONFLICT');
        }
        ksort($stored);
        ksort($payload);

        if ($existing->name !== $class::name() || $existing->schema_version !== $class::version()
            || $existing->owner_module !== 'messenger' || $existing->actor_type !== 'user'
            || $existing->actor_id !== $actor->id || $existing->origin_scope_type !== $scope->type
            || $existing->origin_scope_id !== $scope->id || $stored !== $payload
            || (new DateTimeImmutable($existing->occurred_at))->format('U.u') !== $occurred->format('U.u')) {
            throw new RuntimeException('MESSENGER_EVENT_CONFLICT');
        }

        return true;
    }

    /** @return array{class-string<DomainEvent>, array<string, mixed>, ActorRef} */
    private function channel(Space $space, OutboxRecord $record, ChannelMeta $meta, string $source): array
    {
        $native = $this->channels->find($space->spaceId(), ChannelId::from($meta->chatom_channel_ref));
        $creator = $this->actor($record->payload['created_by'] ?? null);

        if ($native === null || $source !== $native->id->value || $creator->id !== $meta->provisioned_by
            || ! $creator->equals($this->actor($record->payload['__actor'] ?? null))
            || ($record->payload['type'] ?? null) !== $native->type
            || $native->type !== HostChatomChannelTypeMapper::chatomTypeFor($meta->kind)
            || ($record->payload['__resource_revision'] ?? null) !== $native->revision) {
            throw new RuntimeException('MESSENGER_EVENT_SOURCE_MISMATCH');
        }

        return [ChannelCreated::class, ['channel_ref' => $native->id->value, 'kind' => $meta->kind->value], $creator];
    }

    /** @return array{class-string<DomainEvent>, array<string, mixed>, ActorRef} */
    private function member(Space $space, OutboxRecord $record, ChannelMeta $meta): array
    {
        $member = $this->actor($record->payload['member'] ?? null);
        $native = $this->members->find(new FindMember(ChannelId::from($meta->chatom_channel_ref), $member, $space->spaceId()));

        if ($native === null || ($record->payload['role'] ?? null) !== $native->role->value
            || ($record->payload['__resource_revision'] ?? null) !== $native->revision) {
            throw new RuntimeException('MESSENGER_EVENT_SOURCE_MISMATCH');
        }

        return [MemberAdded::class, ['channel_ref' => $meta->chatom_channel_ref, 'user_id' => $member->id],
            $this->actor($record->payload['__actor'] ?? null)];
    }

    /** @return array{class-string<DomainEvent>, array<string, mixed>, ActorRef} */
    private function message(Space $space, OutboxRecord $record, ChannelMeta $meta, string $source): array
    {
        $id = $record->payload['id'] ?? null;

        if (! is_string($id) || $source !== $id) {
            throw new RuntimeException('MESSENGER_EVENT_SOURCE_INVALID');
        }
        $message = $this->messages->find($space->spaceId(), MessageId::from($id));
        $sender = $this->actor($record->payload['sender'] ?? null);

        if ($message === null || $message->channel->value !== $meta->chatom_channel_ref || ! $message->sender->equals($sender)
            || ($record->payload['__resource_revision'] ?? null) !== $message->revision) {
            throw new RuntimeException('MESSENGER_EVENT_SOURCE_MISMATCH');
        }

        return [MessageSent::class, ['channel_ref' => $meta->chatom_channel_ref, 'message_ref' => $id, 'sender_id' => $sender->id], $sender];
    }

    private function actor(mixed $actor): ActorRef
    {
        if (! is_array($actor) || count($actor) !== 2 || ($actor['type'] ?? null) !== 'account'
            || ! is_string($actor['id'] ?? null)) {
            throw new RuntimeException('MESSENGER_EVENT_SOURCE_MISMATCH');
        }

        return ActorRef::of('account', $actor['id']);
    }
}
