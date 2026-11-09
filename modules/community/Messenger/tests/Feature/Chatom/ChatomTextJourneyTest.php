<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Messenger\Application\ChatTranscript\QualifyChatomDriver;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\ChatomDriverQualificationPort;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\ModerationRecord;
use Messenger\Tests\Support\SyntheticP08ChatomWitnesses;

require_once dirname(__DIR__).'/support.php';

it('executes the Chatom text journey with history pagination, moderator hide projection, and Chatom 0.2.0 qualification', function (): void {
    messengerSeedPolicies();

    $witness = new SyntheticP08ChatomWitnesses;
    app()->instance(ChatomDriverQualificationPort::class, $witness);

    $teacherId = (string) Str::uuid7();
    $studentId = (string) Str::uuid7();
    $driver = app(MessengerPort::class);

    $channelRef = messengerRunPlatform(fn () => $driver->createChannel(
        kind: ChannelKind::Group,
        schoolId: null,
        memberUserIds: [$teacherId, $studentId],
    ));

    messengerRunPlatform(function () use ($driver, $channelRef, $teacherId, $studentId, $witness): void {
        ChannelMeta::factory()->create([
            'chatom_channel_ref' => $channelRef->ref,
            'kind' => ChannelKind::Group,
            'school_id' => null,
            'provisioned_by' => $teacherId,
        ]);

        $firstMsg = $driver->send($channelRef, $teacherId, 'Welcome to algebra');
        $secondMsg = $driver->send($channelRef, $studentId, 'Question about task 2');

        $historyBefore = $driver->history($channelRef);
        expect($historyBefore->messages)->toHaveCount(2);

        // Moderator hides the second message; history projection redacts it for normal viewers while reviewHistory preserves it.
        $driver->hide($channelRef, $secondMsg, $teacherId);
        ModerationRecord::factory()->create([
            'chatom_message_ref' => $secondMsg->ref,
            'school_id' => null,
        ]);

        $historyAfter = $driver->history($channelRef);
        $reviewHistory = $driver->reviewHistory($channelRef);
        expect($historyAfter->messages)->toHaveCount(1)
            ->and($historyAfter->messages[0]['ref'])->toBe($firstMsg->ref)
            ->and($reviewHistory->messages)->toHaveCount(2);

        // Verify Chatom 0.2.0 citation pin and retry envelope on the same channel.
        $witness->registerKnowledgeSource('platform', 'knowkit:algebra:1', 2, [$teacherId, $studentId]);
        $qualifier = app(QualifyChatomDriver::class);
        expect($qualifier->checkCitationPin('platform', $channelRef->ref, $studentId, 'knowkit:algebra:1', 2)->allowed)->toBeTrue()
            ->and($qualifier->checkOptimisticRetry('platform', $channelRef->ref, 'client-key-1', ['body' => 'Welcome to algebra'])->allowed)->toBeTrue();
    });
});
