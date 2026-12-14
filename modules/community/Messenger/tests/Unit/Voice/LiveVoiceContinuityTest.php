<?php

declare(strict_types=1);

namespace Messenger\Tests\Unit\Voice;

use Edufy\Runtime\CapabilityUnavailable;
use InvalidArgumentException;
use Messenger\Application\Voice\ProjectVoiceTranscriptPlayout;
use Messenger\Infrastructure\Unavailable\Domain\UnavailableVoiceTranscriptPlayout;
use Messenger\Tests\Support\SyntheticP12MessengerVoiceWitnesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12MessengerVoiceWitnesses.php';

final class LiveVoiceContinuityTest extends TestCase
{
    public function test_unavailable_messenger_voice_playout_fails_closed(): void
    {
        $service = new ProjectVoiceTranscriptPlayout(new UnavailableVoiceTranscriptPlayout);

        $this->expectException(CapabilityUnavailable::class);
        $service->project('school-1', 'chan-1', 'sess-1', 'utt-1', 'turn-1', 'Плановый текст');
    }

    public function test_messenger_projects_planned_transcript_with_unknown_heard_and_links_same_turn_on_replay(): void
    {
        $witness = new SyntheticP12MessengerVoiceWitnesses;
        $service = new ProjectVoiceTranscriptPlayout($witness);

        $receipt = $service->project(
            schoolId: 'school-1',
            channelRef: 'chan-1',
            sessionId: 'sess-1',
            utteranceId: 'utt-1',
            turnId: 'turn-1',
            plannedText: 'Объяснение теоремы Пифагора',
            displayedCodepointRanges: [['start' => 0, 'end' => 10]],
            playedMsRanges: [['start' => 100, 'end' => 200], ['start' => 400, 'end' => 450]],
        );

        self::assertSame('projected', $receipt->status);
        self::assertSame('Объяснение теоремы Пифагора', $receipt->plannedText);
        self::assertNull($receipt->heardText);
        self::assertSame('unknown', $receipt->heardCertainty);
        self::assertFalse($receipt->replayed);
        self::assertSame(SyntheticP12MessengerVoiceWitnesses::WITNESS_KIND, $receipt->witnessKind);

        // Later message representation links to same Turn without triggering a second Turn
        $replayed = $service->project(
            schoolId: 'school-1',
            channelRef: 'chan-1',
            sessionId: 'sess-1',
            utteranceId: 'utt-1',
            turnId: 'turn-1',
            plannedText: 'Объяснение теоремы Пифагора',
            displayedCodepointRanges: [['start' => 0, 'end' => 27]],
            playedMsRanges: [['start' => 100, 'end' => 200], ['start' => 400, 'end' => 450]],
        );
        self::assertTrue($replayed->replayed);
        self::assertSame('turn-1', $replayed->turnId);
        self::assertNull($replayed->heardText);

        $merged = $service->project('school-1', 'chan-1', 'sess-1', 'utt-2', 'turn-2', 'Текст', playedMsRanges: [
            ['start' => 0, 'end' => 300],
            ['start' => 250, 'end' => 500],
        ]);
        self::assertSame([['start' => 0, 'end' => 500]], $merged->playedMsRanges);

        try {
            $service->project('school-1', 'chan-1', 'sess-1', 'utt-3', 'turn-3', 'Текст', displayedCodepointRanges: [
                ['start' => 0, 'end' => 3],
                ['start' => 2, 'end' => 5],
            ]);
            self::fail('Expected overlapping displayed codepoint ranges to be rejected');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('disjoint', $e->getMessage());
        }

        // Rebinding same utterance to a different Turn is rejected
        $this->expectException(RuntimeException::class);
        $service->project('school-1', 'chan-1', 'sess-1', 'utt-1', 'turn-other', 'Объяснение теоремы Пифагора');
    }
}
