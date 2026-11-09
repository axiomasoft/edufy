<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit\Voice;

use AiCore\Application\Voice\CoordinateLiveVoiceContinuity;
use AiCore\Tests\Support\SyntheticP12VoiceWitnesses;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12VoiceWitnesses.php';

final class VoicePlayoutRevokeTest extends TestCase
{
    public function test_before_tts_binding_interrupted_portions_heard_unknown_and_source_revoke(): void
    {
        $witness = new SyntheticP12VoiceWitnesses;
        $service = new CoordinateLiveVoiceContinuity($witness);
        $audioHash = 'sha-256:'.str_repeat('a', 64);
        $respHash1 = 'sha-256:'.str_repeat('b', 64);
        $respHash2 = 'sha-256:'.str_repeat('c', 64);

        // Missing voice consent denies before provider IO
        $denied = $service->admitUtterance('school-1', 'sess-1', 'student-1', 'asst-1', 'in-0', 'item-0', $audioHash, 1, 1, 'consent-1', voiceConsentGranted: false);
        self::assertSame('denied_voice_consent_missing', $denied->status);

        $utt = $service->admitUtterance('school-1', 'sess-1', 'student-1', 'asst-1', 'in-1', 'item-1', $audioHash, 1, 1, 'consent-1');
        $service->finalizeUtterance('school-1', 'sess-1', 'in-1', [
            ['event_id' => 'ev-1', 'position' => 0, 'text' => 'Объясни закон Ома'],
        ], 1, 1);

        $bound1 = $service->bindPlayoutBeforeTts(
            schoolId: 'school-1',
            sessionId: 'sess-1',
            utteranceId: $utt->utteranceId,
            bindingKey: 'bind-v1',
            responseRef: 'resp-1',
            responseVersion: 1,
            responseHash: $respHash1,
            mediaItemId: 'media-1',
            durationMs: 4000,
            textLengthCodepoints: 42,
            plannedText: 'Сила тока прямо пропорциональна напряжению.',
            authRevision: 1,
            contextRevision: 1,
        );
        self::assertSame(1, $bound1->generationEpoch);
        self::assertNull($bound1->heardTranscript);
        self::assertSame('unknown', $bound1->heardCertainty);

        // Interrupted receipt cannot claim portion beyond interrupted_at_ms
        try {
            $service->recordPortionOrInterrupt('school-1', 'sess-1', 'bind-v1', 'rcpt-bad', 'interrupted', [
                ['start' => 0, 'end' => 1200],
            ], interruptedAtMs: 800, generationEpoch: 1, closureRevision: 0, revision: 1, authRevision: 1, contextRevision: 1);
            self::fail('Expected cutoff violation');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('beyond_cutoff', $e->getMessage());
        }

        // Valid interrupted receipt records only attested range; heardTranscript stays null
        $rcpt = $service->recordPortionOrInterrupt('school-1', 'sess-1', 'bind-v1', 'rcpt-1', 'interrupted', [
            ['start' => 100, 'end' => 450],
        ], interruptedAtMs: 800, generationEpoch: 1, closureRevision: 0, revision: 1, authRevision: 1, contextRevision: 1);
        self::assertSame('receipt_recorded', $rcpt->status);
        self::assertNull($rcpt->heardTranscript);
        self::assertSame(800, $rcpt->interruptedAtMs);

        // Newer response version supersedes older media binding
        $bound2 = $service->bindPlayoutBeforeTts(
            schoolId: 'school-1',
            sessionId: 'sess-1',
            utteranceId: $utt->utteranceId,
            bindingKey: 'bind-v2',
            responseRef: 'resp-1',
            responseVersion: 2,
            responseHash: $respHash2,
            mediaItemId: 'media-2',
            durationMs: 3500,
            textLengthCodepoints: 40,
            plannedText: 'Уточнённый ответ по закону Ома.',
            authRevision: 1,
            contextRevision: 1,
        );
        self::assertSame(2, $bound2->generationEpoch);

        // Closing utterance atomically closes open derived media and preserves text fallback + committed domain actions
        $revoked = $service->revokeOrClose('school-1', 'sess-1', 'in-1', 'source_revoked', expectedRevision: 0, authRevision: 1, contextRevision: 1);
        self::assertTrue($revoked->revoked);
        self::assertSame(1, $revoked->closureRevision);
        self::assertTrue($revoked->suppressedTail);
        self::assertTrue($revoked->textFallbackRetained);
        self::assertTrue($revoked->preservedActionEffects);

        // Late receipt on closed media binding is rejected
        $this->expectException(RuntimeException::class);
        $service->recordPortionOrInterrupt('school-1', 'sess-1', 'bind-v2', 'rcpt-late', 'played', [
            ['start' => 0, 'end' => 300],
        ], interruptedAtMs: null, generationEpoch: 2, closureRevision: 0, revision: 1, authRevision: 1, contextRevision: 1);
    }
}
