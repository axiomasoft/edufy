<?php

declare(strict_types=1);

use Chatom\Models\Messages\Message;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Messenger\Application\Moderation\HideMessage;
use Messenger\Application\Moderation\ReviewHistory;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Enums\ModerationRecordStatus;
use Messenger\Domain\Models\ModerationRecord;
use Messenger\Infrastructure\Detectors\HiddenWithoutModeratorDetector;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class);

it('hides a message from ordinary history while retaining reviewer content and moderator audit', function (): void {
    messengerSeedChatom();
    messengerBindPassingPrescreenForModeratorHideTest();

    $school = School::factory()->create();
    $moderator = User::factory()->create();
    $sender = User::factory()->create();
    $port = app(MessengerPort::class);

    $channel = messengerRunForSchool(schoolId: $school->id, operation: fn () => $port->createChannel(
        kind: ChannelKind::Group,
        schoolId: $school->id,
        memberUserIds: [$moderator->id, $sender->id],
    ));
    $hiddenMessage = messengerRunForSchool(schoolId: $school->id, operation: fn () => $port->send(
        channelRef: $channel,
        senderId: $sender->id,
        body: 'moderator-hidden body',
    ));
    $authorDeleted = messengerRunForSchool(schoolId: $school->id, operation: fn () => $port->send(
        channelRef: $channel,
        senderId: $sender->id,
        body: 'author-deleted body',
    ));

    expect(messengerRunForSchool(schoolId: $school->id, operation: fn () => $port->history(channelRef: $channel)->messages))->toHaveCount(2);

    $record = messengerRunForSchool(
        schoolId: $school->id,
        operation: fn () => app(HideMessage::class)->execute(
            channelRef: $channel,
            messageRef: $hiddenMessage,
            moderatorUserId: $moderator->id,
        ),
    );

    messengerRunForSchool(schoolId: $school->id, operation: fn () => $port->delete(
        channelRef: $channel,
        messageRef: $authorDeleted,
        scope: 'everyone',
    ));

    messengerRunForSchool(schoolId: $school->id, operation: function () use ($channel, $port, $record, $moderator, $school, $hiddenMessage, $authorDeleted): void {
        $ordinary = $port->history(channelRef: $channel)->messages;
        $reviewByRef = collect(app(ReviewHistory::class)->execute(channelRef: $channel)->messages)->keyBy('ref');
        $storedHidden = Message::withTrashed()->findOrFail($hiddenMessage->ref);
        $storedAuthorDeleted = Message::withTrashed()->findOrFail($authorDeleted->ref);

        expect($ordinary)->toBe([])
            ->and($record->status)->toBe(ModerationRecordStatus::Hidden)
            ->and($record->hidden_by)->toBe($moderator->id)
            ->and($record->hidden_at)->not->toBeNull()
            ->and($record->school_id)->toBe($school->id)
            ->and(ModerationRecord::query()->where('chatom_message_ref', $authorDeleted->ref)->exists())->toBeFalse()
            ->and($storedHidden->trashed())->toBeTrue()
            ->and($storedHidden->body)->toBe('moderator-hidden body')
            ->and($storedAuthorDeleted->trashed())->toBeTrue()
            ->and($storedAuthorDeleted->body)->toBe('author-deleted body')
            ->and($reviewByRef[$hiddenMessage->ref]['body'])->toBe('moderator-hidden body')
            ->and($reviewByRef[$hiddenMessage->ref]['moderation_hidden'])->toBeTrue()
            ->and($reviewByRef[$authorDeleted->ref]['body'])->toBeNull()
            ->and($reviewByRef[$authorDeleted->ref]['moderation_hidden'])->toBeFalse()
            ->and(app(HiddenWithoutModeratorDetector::class)->recordIds())->toBe([]);
    });
});

function messengerBindPassingPrescreenForModeratorHideTest(): void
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
