<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Voice;

use AiCore\Application\Voice\CoordinateLiveVoiceContinuity;
use AiCore\Contracts\Voice\LiveVoiceContinuityPort;
use AiCore\Tests\Support\SyntheticP12VoiceWitnesses;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12VoiceWitnesses.php';

final class LiveVoiceContinuityTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_aicore_container_fails_closed_by_default_and_qualifies_live_voice_continuity_on_pg19(): void
    {
        $pgVersion = (string) (DB::selectOne('SHOW server_version')->server_version ?? '');
        self::assertStringStartsWith('19.', $pgVersion);

        $defaultService = $this->app->make(CoordinateLiveVoiceContinuity::class);
        try {
            $defaultService->admitUtterance(
                schoolId: (string) Str::uuid(),
                sessionId: (string) Str::uuid(),
                learnerId: (string) Str::uuid(),
                assistantBindingId: 'asst-tutor-1',
                inputKey: 'in-1',
                inputItemId: 'item-1',
                audioHash: 'sha-256:'.str_repeat('a', 64),
                authRevision: 1,
                contextRevision: 1,
                consentRef: 'consent-1',
            );
            self::fail('Expected default UnavailableLiveVoiceContinuity to fail closed');
        } catch (CapabilityUnavailable $e) {
            self::assertStringContainsString('ai.voice.loqum_continuity', $e->getMessage());
        }

        $witness = new SyntheticP12VoiceWitnesses;
        $this->app->instance(LiveVoiceContinuityPort::class, $witness);
        $this->app->forgetInstance(CoordinateLiveVoiceContinuity::class);
        $service = $this->app->make(CoordinateLiveVoiceContinuity::class);

        $schoolId = (string) Str::uuid();
        $sessionId = (string) Str::uuid();
        $learnerId = (string) Str::uuid();
        $hash = 'sha-256:'.str_repeat('f', 64);

        $admitted = $service->admitUtterance($schoolId, $sessionId, $learnerId, 'asst-1', 'utt-key-1', 'audio-item-1', $hash, 1, 1, 'consent-voice-1');
        self::assertSame('admitted', $admitted->status);

        $finalized = $service->finalizeUtterance($schoolId, $sessionId, 'utt-key-1', [
            ['event_id' => 'seg-0', 'position' => 0, 'text' => 'Реши'],
            ['event_id' => 'seg-1', 'position' => 1, 'text' => 'уравнение'],
        ], 1, 1);
        self::assertSame('finalized', $finalized->status);
        self::assertSame('Реши уравнение', $finalized->plannedTranscript);
        self::assertNull($finalized->heardTranscript);
        self::assertSame('unknown', $finalized->heardCertainty);
        self::assertSame(SyntheticP12VoiceWitnesses::WITNESS_KIND, $finalized->witnessKind);
    }
}
