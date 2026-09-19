<?php

declare(strict_types=1);

use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Models\Messages\Message;
use Identity\Domain\Models\User;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Enums\ChannelKind;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Models\ModerationRecord;
use Messenger\Infrastructure\Persistence\ModerationRecordStoreRepository;
use Mockery;
use Moderation\Contracts\PrescreenGate;
use RuntimeException;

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
