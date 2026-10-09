<?php

declare(strict_types=1);

use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Models\Attachments\Attachment;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Identity\Domain\Models\User;
use Messenger\Application\Holding\ReleaseHeldMessage;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Models\ModerationRecord;
use Messenger\Infrastructure\Chatom\HostChatomChannelTypeMapper;
use Messenger\Infrastructure\Persistence\ModerationRecordStoreRepository;

require_once __DIR__.'/support.php';

describe('Chatom messenger driver', function (): void {
    it('creates a deterministic direct channel for the same pair', function (): void {
        messengerSeedChatom();

        $first = User::factory()->create();
        $second = User::factory()->create();
        $driver = app(MessengerPort::class);

        $firstRef = messengerRunPlatform(fn () => $driver->direct(
            firstUserId: $first->id,
            secondUserId: $second->id,
        ));
        $secondRef = messengerRunPlatform(fn () => $driver->direct(
            firstUserId: $first->id,
            secondUserId: $second->id,
        ));

        expect($firstRef->ref)->toBe($secondRef->ref);
    });

    it('maps every host channel kind to the canonical chatom type on create', function (ChannelKind $kind, string $expectedType): void {
        messengerSeedChatom();

        $owner = User::factory()->create();
        $driver = app(MessengerPort::class);

        $channelRef = messengerRunPlatform(fn () => $driver->createChannel(
            kind: $kind,
            schoolId: null,
            memberUserIds: [$owner->id],
        ));

        $channel = Channel::query()->findOrFail($channelRef->ref);

        expect($channel->type)->toBe($expectedType)
            ->and(HostChatomChannelTypeMapper::chatomTypeFor(kind: $kind))->toBe($expectedType);
    })->with([
        'class' => [ChannelKind::ClassChannel, 'edufy_announcement'],
        'announcement' => [ChannelKind::Announcement, 'edufy_announcement'],
        'group' => [ChannelKind::Group, 'edufy_group'],
        'subject' => [ChannelKind::Subject, 'edufy_group'],
        'club' => [ChannelKind::Club, 'edufy_group'],
        'parent_chat' => [ChannelKind::ParentChat, 'edufy_group'],
        'direct_kind' => [ChannelKind::Direct, 'direct'],
    ]);

    it('rejects send from class channel member without send grant', function (): void {
        messengerSeedChatom();
        messengerMockPrescreenPublished();

        $owner = User::factory()->create();
        $member = User::factory()->create();
        $driver = app(MessengerPort::class);

        $channelRef = messengerRunPlatform(fn () => $driver->createChannel(
            kind: ChannelKind::ClassChannel,
            schoolId: null,
            memberUserIds: [$owner->id, $member->id],
        ));

        messengerRunPlatform(function () use ($driver, $channelRef, $member): void {
            expect(fn () => $driver->send(
                channelRef: $channelRef,
                senderId: $member->id,
                body: 'class member post',
            ))->toThrow(MessageRejectedException::class);
        });
    });

    it('rejects send from announcement channel member without send grant', function (): void {
        messengerSeedChatom();
        messengerMockPrescreenPublished();

        $owner = User::factory()->create();
        $member = User::factory()->create();
        $driver = app(MessengerPort::class);

        $channelRef = messengerRunPlatform(fn () => $driver->createChannel(
            kind: ChannelKind::Announcement,
            schoolId: null,
            memberUserIds: [$owner->id, $member->id],
        ));

        messengerRunPlatform(function () use ($driver, $channelRef, $member): void {
            expect(fn () => $driver->send(
                channelRef: $channelRef,
                senderId: $member->id,
                body: 'member announcement',
            ))->toThrow(MessageRejectedException::class);
        });
    });

    it('does not persist hard_block messages in chatom history', function (): void {
        messengerSeedChatom();
        messengerMockPrescreenRejected();

        $owner = User::factory()->create();
        $driver = app(MessengerPort::class);

        $channelRef = messengerRunPlatform(fn () => $driver->createChannel(
            kind: ChannelKind::Group,
            schoolId: null,
            memberUserIds: [$owner->id],
        ));

        messengerRunPlatform(function () use ($driver, $channelRef, $owner): void {
            try {
                $driver->send(
                    channelRef: $channelRef,
                    senderId: $owner->id,
                    body: 'blocked content',
                );
            } catch (MessageRejectedException) {
                // expected
            }

            expect(Message::query()->count())->toBe(0)
                ->and(HeldMessage::query()->count())->toBe(1)
                ->and($driver->history(channelRef: $channelRef)->messages)->toBe([]);
        });
    });

    it('rejects unsupported attachment payloads instead of dropping them', function (): void {
        messengerSeedChatom();
        messengerMockPrescreenPublished();

        $owner = User::factory()->create();
        $driver = app(MessengerPort::class);

        $channelRef = messengerRunPlatform(fn () => $driver->createChannel(
            kind: ChannelKind::Group,
            schoolId: null,
            memberUserIds: [$owner->id],
        ));

        messengerRunPlatform(function () use ($driver, $channelRef, $owner): void {
            expect(fn () => $driver->send(
                channelRef: $channelRef,
                senderId: $owner->id,
                body: 'with bad attachment',
                attachments: [['file_id' => 'legacy-only']],
            ))->toThrow(InvalidArgumentException::class);

            expect(Message::query()->count())->toBe(0)
                ->and(Attachment::query()->count())->toBe(0);
        });
    });

    it('round-trips text and attachments through send and history', function (): void {
        messengerSeedChatom();
        messengerMockPrescreenPublished();

        $owner = User::factory()->create();
        $driver = app(MessengerPort::class);
        $attachment = messengerSampleAttachment();

        $channelRef = messengerRunPlatform(fn () => $driver->createChannel(
            kind: ChannelKind::Group,
            schoolId: null,
            memberUserIds: [$owner->id],
        ));

        messengerRunPlatform(function () use ($driver, $channelRef, $owner, $attachment): void {
            $driver->send(
                channelRef: $channelRef,
                senderId: $owner->id,
                body: 'see attachment',
                attachments: [$attachment],
            );

            expect(Attachment::query()->count())->toBe(1);

            $history = $driver->history(channelRef: $channelRef);

            expect($history->messages)->toHaveCount(1)
                ->and($history->messages[0]['body'])->toBe('see attachment')
                ->and($history->messages[0]['attachments'])->toEqual([$attachment]);
        });
    });

    it('preserves attachments on held hard block and re-sends them on release', function (): void {
        messengerSeedChatom();
        messengerMockPrescreenRejected();

        $owner = User::factory()->create();
        $driver = app(MessengerPort::class);
        $attachment = messengerSampleAttachment();

        $channelRef = messengerRunPlatform(fn () => $driver->createChannel(
            kind: ChannelKind::Group,
            schoolId: null,
            memberUserIds: [$owner->id],
        ));

        messengerRunPlatform(function () use ($driver, $channelRef, $owner, $attachment): void {
            try {
                $driver->send(
                    channelRef: $channelRef,
                    senderId: $owner->id,
                    body: 'blocked with file',
                    attachments: [$attachment],
                );
            } catch (MessageRejectedException) {
                // expected
            }

            $held = HeldMessage::query()->sole();

            expect($held->attachments)->toEqual([$attachment])
                ->and(Message::query()->count())->toBe(0)
                ->and(Attachment::query()->count())->toBe(0);
        });

        messengerMockPrescreenPublished();

        messengerRunPlatform(function () use ($channelRef, $attachment): void {
            $held = HeldMessage::query()->sole();

            app(ReleaseHeldMessage::class)->execute(held: $held);

            expect(Attachment::query()->count())->toBe(1);

            $history = app(MessengerPort::class)->history(channelRef: $channelRef);

            expect($history->messages)->toHaveCount(1)
                ->and($history->messages[0]['attachments'])->toEqual([$attachment]);
        });
    });

    it('rolls back message and moderation record in one transaction', function (): void {
        messengerSeedChatom();
        messengerMockPrescreenPublishedWithWarn();

        $records = Mockery::mock(ModerationRecordStoreRepository::class);
        $records->shouldReceive('createForMessage')->andThrow(new RuntimeException('forced moderation record failure'));
        app()->instance(ModerationRecordStoreRepository::class, $records);

        $owner = User::factory()->create();
        $driver = app(MessengerPort::class);

        $channelRef = messengerRunPlatform(fn () => $driver->createChannel(
            kind: ChannelKind::Group,
            schoolId: null,
            memberUserIds: [$owner->id],
        ));

        messengerRunPlatform(function () use ($driver, $channelRef, $owner): void {
            expect(fn () => $driver->send(
                channelRef: $channelRef,
                senderId: $owner->id,
                body: 'warn body',
            ))->toThrow(RuntimeException::class);

            expect(Message::query()->count())->toBe(0)
                ->and(ModerationRecord::query()->count())->toBe(0);
        });
    });
});

function messengerMockPrescreenPublished(): void
{
    app()->instance(PrescreenGate::class, new class implements PrescreenGate
    {
        public function screen(array $request): array
        {
            return [
                'state' => 'published',
                'published_body' => is_string($request['body'] ?? null) ? $request['body'] : '',
            ];
        }

        public function resolveHeld(array $resolution): array
        {
            return ['state' => 'published'];
        }
    });
}

function messengerMockPrescreenRejected(): void
{
    app()->instance(PrescreenGate::class, new class implements PrescreenGate
    {
        public function screen(array $request): array
        {
            return [
                'state' => 'rejected',
                'reasons' => ['policy'],
            ];
        }

        public function resolveHeld(array $resolution): array
        {
            return ['state' => 'rejected', 'reasons' => ['policy']];
        }
    });
}

function messengerMockPrescreenPublishedWithWarn(): void
{
    app()->instance(PrescreenGate::class, new class implements PrescreenGate
    {
        public function screen(array $request): array
        {
            return [
                'state' => 'published',
                'published_body' => is_string($request['body'] ?? null) ? $request['body'] : '',
                'moderation_verdict' => 'warn',
            ];
        }

        public function resolveHeld(array $resolution): array
        {
            return ['state' => 'published'];
        }
    });
}
