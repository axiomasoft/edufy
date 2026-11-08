<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit\Voice;

use AiCore\Application\Voice\CoordinateLiveVoiceContinuity;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableLiveVoiceContinuity;
use AiCore\Tests\Support\SyntheticP12VoiceWitnesses;
use Edufy\Runtime\CapabilityUnavailable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12VoiceWitnesses.php';

final class LiveVoiceContinuityTest extends TestCase
{
    public function test_unavailable_voice_continuity_port_fails_closed(): void
    {
        $service = new CoordinateLiveVoiceContinuity(new UnavailableLiveVoiceContinuity);

        $this->expectException(CapabilityUnavailable::class);
        $service->admitUtterance(
            schoolId: 'school-1',
            sessionId: 'sess-1',
            learnerId: 'student-1',
            assistantBindingId: 'asst-1',
            inputKey: 'in-1',
            inputItemId: 'item-1',
            audioHash: 'sha-256:'.str_repeat('a', 64),
            authRevision: 1,
            contextRevision: 1,
            consentRef: 'consent-voice-1',
        );
    }

    public function test_utterance_admission_finalization_reconnect_dedup_and_distinct_equal_utterances(): void
    {
        $witness = new SyntheticP12VoiceWitnesses;
        $service = new CoordinateLiveVoiceContinuity($witness);
        $hash1 = 'sha-256:'.str_repeat('1', 64);
        $hash2 = 'sha-256:'.str_repeat('2', 64);

        $admitted = $service->admitUtterance('school-1', 'sess-1', 'student-1', 'asst-1', 'in-key-1', 'item-1', $hash1, 1, 1, 'consent-1');
        self::assertSame('admitted', $admitted->status);
        self::assertFalse($admitted->replayed);
        self::assertNull($admitted->heardTranscript);
        self::assertSame(SyntheticP12VoiceWitnesses::WITNESS_KIND, $admitted->witnessKind);

        // Reconnect retry with same inputKey and body recovers same utteranceId
        $retry = $service->admitUtterance('school-1', 'sess-1', 'student-1', 'asst-1', 'in-key-1', 'item-1', $hash1, 1, 1, 'consent-1');
        self::assertSame($admitted->utteranceId, $retry->utteranceId);
        self::assertTrue($retry->replayed);

        // Interim cannot create Turn
        try {
            $service->finalizeUtterance('school-1', 'sess-1', 'in-key-1', [
                ['event_id' => 'ev-1', 'position' => 0, 'text' => 'да'],
            ], 1, 1, isInterim: true);
            self::fail('Expected interim rejection');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('interim', $e->getMessage());
        }

        // Ordered final roster seals whole utterance into one Turn; distinct equal text ("да да") survives
        $finalized = $service->finalizeUtterance('school-1', 'sess-1', 'in-key-1', [
            ['event_id' => 'ev-1', 'position' => 0, 'text' => 'да'],
            ['event_id' => 'ev-2', 'position' => 1, 'text' => 'да'],
        ], 1, 1);
        self::assertSame('finalized', $finalized->status);
        self::assertSame('да да', $finalized->plannedTranscript);
        self::assertNull($finalized->heardTranscript);
        self::assertNotNull($finalized->turnId);

        // Duplicate finalization replay returns same Turn
        $finalReplay = $service->finalizeUtterance('school-1', 'sess-1', 'in-key-1', [
            ['event_id' => 'ev-1', 'position' => 0, 'text' => 'да'],
            ['event_id' => 'ev-2', 'position' => 1, 'text' => 'да'],
        ], 1, 1);
        self::assertSame($finalized->turnId, $finalReplay->turnId);
        self::assertTrue($finalReplay->replayed);

        // Second intentional utterance with same text gets distinct utteranceId and turnId
        $admitted2 = $service->admitUtterance('school-1', 'sess-1', 'student-1', 'asst-1', 'in-key-2', 'item-2', $hash2, 1, 1, 'consent-1');
        $finalized2 = $service->finalizeUtterance('school-1', 'sess-1', 'in-key-2', [
            ['event_id' => 'ev-3', 'position' => 0, 'text' => 'да да'],
        ], 1, 1);
        self::assertNotSame($admitted->utteranceId, $admitted2->utteranceId);
        self::assertNotSame($finalized->turnId, $finalized2->turnId);

        // Adopting already used audio item with a new key fails closed
        $this->expectException(RuntimeException::class);
        $service->admitUtterance('school-1', 'sess-1', 'student-1', 'asst-1', 'in-key-3', 'item-1', $hash1, 1, 1, 'consent-1');
    }
}
