<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Messenger\Application\ChatTranscript\QualifyChatomDriver;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\ChatomDriverQualificationPort;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\HeldMessageVerdict;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Tests\Support\SyntheticP08ChatomWitnesses;

require_once dirname(__DIR__).'/support.php';

it('keeps held messages out of visible history, suppresses push for tombstoned or held messages, and enforces privacy conformance', function (): void {
    messengerSeedPolicies();
    $witness = new SyntheticP08ChatomWitnesses;
    app()->instance(ChatomDriverQualificationPort::class, $witness);

    $authorId = (string) Str::uuid7();
    $peerId = (string) Str::uuid7();
    $schoolId = (string) Str::uuid7();
    $driver = app(MessengerPort::class);

    $channelRef = messengerRunForSchool($schoolId, fn () => $driver->createChannel(
        kind: ChannelKind::Group,
        schoolId: $schoolId,
        memberUserIds: [$authorId, $peerId],
    ));

    messengerRunForSchool($schoolId, function () use ($driver, $channelRef, $authorId, $peerId, $schoolId): void {
        $published = $driver->send($channelRef, $authorId, 'Personal student note');
        expect($driver->history($channelRef)->messages)->toHaveCount(1);

        // Hide/tombstone message in channel history and verify push suppression.
        $driver->hide($channelRef, $published, $authorId);
        expect($driver->history($channelRef)->messages)->toHaveCount(0);

        $pushForTombstoned = app(QualifyChatomDriver::class)->checkPushPrivacy(
            $channelRef->ref,
            $published->ref,
            $peerId,
            'tombstoned',
            'offline',
        );
        expect($pushForTombstoned->allowed)->toBeFalse()
            ->and($pushForTombstoned->metadata['push_dispatched'])->toBeFalse();

        // Held message stays in HeldMessage table, out of visible channel history, and suppresses push.
        $held = HeldMessage::factory()->create([
            'chatom_channel_ref' => $channelRef->ref,
            'sender_id' => $peerId,
            'school_id' => $schoolId,
            'body' => 'Unsafe message held for review',
            'verdict' => HeldMessageVerdict::HardBlock,
            'status' => HeldMessageStatus::Held,
        ]);

        expect($held)->toBeInstanceOf(HeldMessage::class)
            ->and($held->status)->toBe(HeldMessageStatus::Held)
            ->and($driver->history($channelRef)->messages)->toHaveCount(0);

        $pushDecision = app(QualifyChatomDriver::class)->checkPushPrivacy(
            $channelRef->ref,
            $held->id,
            $peerId,
            'held',
            'offline',
        );
        expect($pushDecision->allowed)->toBeFalse()
            ->and($pushDecision->redacted)->toBeTrue()
            ->and($pushDecision->metadata['body_leaked'])->toBeFalse();
    });
});
