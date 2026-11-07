<?php

declare(strict_types=1);

namespace AiCore\Contracts\ChatTranscript;

interface AsyncSourceCustodyPort
{
    public function registerLineageBeforeEncryption(
        string $schoolId,
        string $sessionId,
        string $payloadId,
        string $sourceRef,
        int $sourceRevision,
        string $purpose,
        string $classification,
    ): SourceCustodyDecision;

    public function verifyDereferenceCustody(
        string $schoolId,
        string $sessionId,
        string $payloadId,
        string $viewerAccountId,
        string $purpose,
    ): SourceCustodyDecision;

    public function invalidateSource(
        string $schoolId,
        string $sessionId,
        string $sourceRef,
        int $watermark,
        string $reason,
    ): SourceCustodyDecision;
}
