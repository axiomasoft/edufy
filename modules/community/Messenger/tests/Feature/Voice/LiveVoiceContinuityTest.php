<?php

declare(strict_types=1);

namespace Messenger\Tests\Feature\Voice;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Messenger\Application\Voice\ProjectVoiceTranscriptPlayout;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutPort;
use Messenger\Tests\Support\SyntheticP12MessengerVoiceWitnesses;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12MessengerVoiceWitnesses.php';

final class LiveVoiceContinuityTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_messenger_voice_transcript_projection_fails_closed_by_default_and_qualifies_on_pg19(): void
    {
        $pgVersion = (string) (DB::selectOne('SHOW server_version')->server_version ?? '');
        self::assertStringStartsWith('19.', $pgVersion);

        $defaultService = $this->app->make(ProjectVoiceTranscriptPlayout::class);
        try {
            $defaultService->project((string) Str::uuid(), 'chan-1', 'sess-1', 'utt-1', 'turn-1', 'Текст');
            self::fail('Expected UnavailableVoiceTranscriptPlayout to fail closed');
        } catch (CapabilityUnavailable $e) {
            self::assertStringContainsString('community.messenger.voice_transcript_playout', $e->getMessage());
        }

        $witness = new SyntheticP12MessengerVoiceWitnesses;
        $this->app->instance(VoiceTranscriptPlayoutPort::class, $witness);
        $this->app->forgetInstance(ProjectVoiceTranscriptPlayout::class);
        $service = $this->app->make(ProjectVoiceTranscriptPlayout::class);

        $schoolId = (string) Str::uuid();
        $receipt = $service->project(
            schoolId: $schoolId,
            channelRef: 'chan-voice-1',
            sessionId: 'sess-voice-1',
            utteranceId: 'utt-voice-1',
            turnId: 'turn-voice-1',
            plannedText: 'Плановый ответ тьютора в канале',
            displayedCodepointRanges: [['start' => 0, 'end' => 15]],
            playedMsRanges: [['start' => 0, 'end' => 1000]],
        );

        self::assertSame('projected', $receipt->status);
        self::assertNull($receipt->heardText);
        self::assertSame('unknown', $receipt->heardCertainty);
        self::assertSame(SyntheticP12MessengerVoiceWitnesses::WITNESS_KIND, $receipt->witnessKind);
    }
}
