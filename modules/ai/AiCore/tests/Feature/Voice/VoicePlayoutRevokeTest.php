<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Voice;

use AiCore\Application\Voice\CoordinateLiveVoiceContinuity;
use AiCore\Contracts\Voice\LiveVoiceContinuityPort;
use AiCore\Tests\Support\SyntheticP12VoiceWitnesses;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12VoiceWitnesses.php';

final class VoicePlayoutRevokeTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_aicore_voice_playout_portion_interrupt_and_revoke_preserve_text_and_unknown_heard_on_pg16(): void
    {
        $pgVersion = (string) (DB::selectOne('SHOW server_version')->server_version ?? '');
        self::assertStringStartsWith('16.', $pgVersion);

        $witness = new SyntheticP12VoiceWitnesses;
        $this->app->instance(LiveVoiceContinuityPort::class, $witness);
        $this->app->forgetInstance(CoordinateLiveVoiceContinuity::class);
        $service = $this->app->make(CoordinateLiveVoiceContinuity::class);

        $schoolId = (string) Str::uuid();
        $sessionId = (string) Str::uuid();
        $learnerId = (string) Str::uuid();
        $audioHash = 'sha-256:'.str_repeat('d', 64);
        $respHash = 'sha-256:'.str_repeat('e', 64);

        $utt = $service->admitUtterance($schoolId, $sessionId, $learnerId, 'asst-1', 'utt-revoke-1', 'item-r1', $audioHash, 1, 1, 'consent-v1');
        $service->finalizeUtterance($schoolId, $sessionId, 'utt-revoke-1', [
            ['event_id' => 'ev-0', 'position' => 0, 'text' => 'Что такое фотосинтез?'],
        ], 1, 1);

        $bound = $service->bindPlayoutBeforeTts(
            schoolId: $schoolId,
            sessionId: $sessionId,
            utteranceId: $utt->utteranceId,
            bindingKey: 'media-bind-1',
            responseRef: 'resp-photo-1',
            responseVersion: 1,
            responseHash: $respHash,
            mediaItemId: 'tts-item-1',
            durationMs: 5000,
            textLengthCodepoints: 50,
            plannedText: 'Фотосинтез — процесс образования органических веществ на свету.',
            authRevision: 1,
            contextRevision: 1,
        );
        self::assertSame('media_bound', $bound->status);
        self::assertNull($bound->heardTranscript);

        $played = $service->recordPortionOrInterrupt(
            schoolId: $schoolId,
            sessionId: $sessionId,
            bindingKey: 'media-bind-1',
            receiptKey: 'rcpt-play-1',
            kind: 'played',
            portions: [['start' => 100, 'end' => 200], ['start' => 400, 'end' => 450]],
            interruptedAtMs: null,
            generationEpoch: $bound->generationEpoch,
            closureRevision: 0,
            revision: 1,
            authRevision: 1,
            contextRevision: 1,
        );
        self::assertNull($played->heardTranscript);
        self::assertCount(2, $played->attestedPortions);

        $revoke = $service->revokeOrClose($schoolId, $sessionId, 'utt-revoke-1', 'consent_withdrawn', 0, 1, 1);
        self::assertTrue($revoke->revoked);
        self::assertTrue($revoke->textFallbackRetained);
        self::assertTrue($revoke->preservedActionEffects);
        self::assertSame(1, $revoke->closureRevision);
    }
}
