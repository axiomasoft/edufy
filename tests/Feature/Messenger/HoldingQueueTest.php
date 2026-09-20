<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Illuminate\Support\Str;
use Messenger\Application\Holding\HoldingQueue;
use Messenger\Application\Holding\ReleaseHeldMessage;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Infrastructure\Drivers\FakeMessengerDriver;
use Moderation\Domain\Models\Report;

require_once __DIR__.'/support.php';

describe('Messenger holding queue', function (): void {
    it('does not call the driver on hard_block and creates one held and report pair', function (): void {
        messengerSeedPolicies();

        $sender = User::factory()->create();
        $channelRef = (string) Str::uuid7();
        $driver = app(FakeMessengerDriver::class);
        $beforeSendCalls = $driver->sendCallCount;

        $held = messengerRunPlatform(function () use ($channelRef, $sender, $driver, $beforeSendCalls): HeldMessage {
            $heldMessage = app(HoldingQueue::class)->enqueueHardBlock(
                channelRef: $channelRef,
                senderId: $sender->id,
                body: 'blocked body',
            );

            expect($driver->sendCallCount)->toBe($beforeSendCalls)
                ->and(HeldMessage::query()->count())->toBe(1)
                ->and(Report::query()->count())->toBe(1);

            return $heldMessage;
        });

        expect($held->status)->toBe(HeldMessageStatus::Blocked)
            ->and($held->report_id)->not->toBeNull();
    });

    it('re-sends through the gate on release and stores released_message_ref', function (): void {
        messengerSeedPolicies();

        $sender = User::factory()->create();
        $channelRef = (string) Str::uuid7();

        $held = messengerRunPlatform(fn () => app(HoldingQueue::class)->enqueueHardBlock(
            channelRef: $channelRef,
            senderId: $sender->id,
            body: 'released body',
        ));

        $released = messengerRunPlatform(fn () => app(ReleaseHeldMessage::class)->execute(held: $held));

        expect($released->status->value)->toBe('released')
            ->and($released->released_message_ref)->not->toBeNull()
            ->and(app(FakeMessengerDriver::class)->sendCallCount)->toBe(1);
    });
});
