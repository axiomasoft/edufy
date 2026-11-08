<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\ChatTranscript\AsyncSourceCustodyPort;
use AiCore\Contracts\ChatTranscript\SourceCustodyDecision;
use Edufy\Runtime\CapabilityUnavailable;

final class UnavailableAsyncSourceCustody implements AsyncSourceCustodyPort
{
    public function registerLineageBeforeEncryption(
        string $schoolId,
        string $sessionId,
        string $payloadId,
        string $sourceRef,
        int $sourceRevision,
        string $purpose,
        string $classification,
    ): SourceCustodyDecision {
        throw new CapabilityUnavailable('ai.chat_transcript.async_source_custody', 'ai', 'async_source_custody_protocol_not_configured');
    }

    public function verifyDereferenceCustody(
        string $schoolId,
        string $sessionId,
        string $payloadId,
        string $viewerAccountId,
        string $purpose,
    ): SourceCustodyDecision {
        throw new CapabilityUnavailable('ai.chat_transcript.async_source_custody', 'ai', 'async_source_custody_protocol_not_configured');
    }

    public function invalidateSource(
        string $schoolId,
        string $sessionId,
        string $sourceRef,
        int $watermark,
        string $reason,
    ): SourceCustodyDecision {
        throw new CapabilityUnavailable('ai.chat_transcript.async_source_custody', 'ai', 'async_source_custody_protocol_not_configured');
    }
}
