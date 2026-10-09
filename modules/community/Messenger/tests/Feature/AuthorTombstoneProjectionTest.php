<?php

declare(strict_types=1);

use Chatom\Models\Messages\Message;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerPort;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

it('tombstones a deleted message from the sender history while retaining its stored row', function (): void {
    messengerSeedChatom();
    messengerBindPassingPrescreenForTombstoneTest();

    $sender = User::factory()->create();
    $port = app(MessengerPort::class);
    $channel = messengerRunPlatform(fn () => $port->createChannel(
        kind: ChannelKind::Group,
        schoolId: null,
        memberUserIds: [$sender->id],
    ));
    $message = messengerRunPlatform(fn () => $port->send(
        channelRef: $channel,
        senderId: $sender->id,
        body: 'author-owned message',
    ));

    expect(messengerRunPlatform(fn () => $port->history(channelRef: $channel)->messages))->toHaveCount(1);

    messengerRunPlatform(fn () => $port->delete(
        channelRef: $channel,
        messageRef: $message,
        scope: 'everyone',
    ));

    expect(messengerRunPlatform(fn () => $port->history(channelRef: $channel)->messages))->toBe([])
        ->and(DB::table((new Message)->getTable())->where('id', $message->ref)->exists())->toBeTrue();
});

function messengerBindPassingPrescreenForTombstoneTest(): void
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
