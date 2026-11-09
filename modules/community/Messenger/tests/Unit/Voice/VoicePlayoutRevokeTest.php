<?php

declare(strict_types=1);

namespace Messenger\Tests\Unit\Voice;

use InvalidArgumentException;
use Messenger\Application\Voice\ProjectVoiceTranscriptPlayout;
use Messenger\Tests\Support\SyntheticP12MessengerVoiceWitnesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2).'/Support/SyntheticP12MessengerVoiceWitnesses.php';

final class VoicePlayoutRevokeTest extends TestCase
{
    public function test_barge_in_cut_and_consent_or_moderation_revoke_fencing(): void
    {
        $witness = new SyntheticP12MessengerVoiceWitnesses;
        $service = new ProjectVoiceTranscriptPlayout($witness);

        $service->project(
            schoolId: 'school-1',
            channelRef: 'chan-1',
            sessionId: 'sess-1',
            utteranceId: 'utt-1',
            turnId: 'turn-1',
            plannedText: 'Полный текст ответа тьютора',
            displayedCodepointRanges: [['start' => 0, 'end' => 12]],
            playedMsRanges: [['start' => 0, 'end' => 400]],
        );

        // Played range beyond interrupted_at_ms is rejected
        try {
            $service->project(
                schoolId: 'school-1',
                channelRef: 'chan-1',
                sessionId: 'sess-1',
                utteranceId: 'utt-2',
                turnId: 'turn-2',
                plannedText: 'Второй ответ',
                displayedCodepointRanges: [],
                playedMsRanges: [['start' => 0, 'end' => 900]],
                interruptedAtMs: 500,
            );
            self::fail('Expected cutoff failure');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('interrupted_at_ms', $e->getMessage());
        }

        // Barge-in cut updates closureRevision without inferring heard text
        $cut = $service->cutOrRevoke('school-1', 'chan-1', 'sess-1', 'utt-1', 'barge_in_interrupted', 450, expectedClosureRevision: 0);
        self::assertSame('barge_in_cut', $cut->status);
        self::assertSame(1, $cut->closureRevision);
        self::assertFalse($cut->revoked);
        self::assertNull($cut->heardText);

        // Consent/moderation revoke marks projection revoked and increments closureRevision
        $revoked = $service->cutOrRevoke('school-1', 'chan-1', 'sess-1', 'utt-1', 'moderation_revoked', 450, expectedClosureRevision: 1);
        self::assertSame('revoked', $revoked->status);
        self::assertTrue($revoked->revoked);
        self::assertSame('moderation_revoked', $revoked->revokeReason);
        self::assertSame(2, $revoked->closureRevision);

        // Subsequent projection on revoked utterance is refused
        $this->expectException(RuntimeException::class);
        $service->project('school-1', 'chan-1', 'sess-1', 'utt-1', 'turn-1', 'Полный текст ответа тьютора');
    }
}
