<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutPort;
use Messenger\Contracts\Voice\VoiceTranscriptPlayoutReceipt;

final class UnavailableVoiceTranscriptPlayout implements VoiceTranscriptPlayoutPort
{
    public function projectVoiceTurnTranscript(
        string $schoolId,
        string $channelRef,
        string $sessionId,
        string $utteranceId,
        string $turnId,
        string $plannedText,
        array $displayedCodepointRanges,
        array $playedMsRanges,
        ?int $interruptedAtMs,
        int $generationEpoch,
        int $closureRevision,
    ): VoiceTranscriptPlayoutReceipt {
        throw new CapabilityUnavailable('community.messenger.voice_transcript_playout', 'community', 'loqum_voice_playout_bridge_not_configured');
    }

    public function applyBargeInOrRevokeCut(
        string $schoolId,
        string $channelRef,
        string $sessionId,
        string $utteranceId,
        string $reason,
        ?int $interruptedAtMs,
        int $expectedClosureRevision,
    ): VoiceTranscriptPlayoutReceipt {
        throw new CapabilityUnavailable('community.messenger.voice_transcript_playout', 'community', 'loqum_voice_playout_bridge_not_configured');
    }
}
