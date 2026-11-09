<?php

declare(strict_types=1);

namespace AiCore\Application\ChatTranscript;

use AiCore\Contracts\ChatTranscript\AsyncSourceCustodyPort;
use AiCore\Contracts\ChatTranscript\SourceCustodyDecision;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

/**
 * Verifies committed source lineage before encryption and enforces source fence watermarks
 * and tombstone closure across asynchronous transcript turns and derived payloads.
 */
final readonly class VerifyAsyncSourceCustody
{
    public function __construct(
        private AsyncSourceCustodyPort $custody,
        private TenantContext $tenant,
    ) {}

    public function registerBeforeEncryption(
        string $schoolId,
        string $sessionId,
        string $payloadId,
        string $sourceRef,
        int $sourceRevision,
        string $purpose,
        string $classification,
    ): SourceCustodyDecision {
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($sourceRevision < 1 || trim($sourceRef) === '' || trim($payloadId) === '') {
            throw new DomainException('ASYNC_SOURCE_LINEAGE_REQUIRES_POSITIVE_REVISION');
        }

        return $this->custody->registerLineageBeforeEncryption(
            schoolId: $schoolId,
            sessionId: $sessionId,
            payloadId: $payloadId,
            sourceRef: $sourceRef,
            sourceRevision: $sourceRevision,
            purpose: $purpose,
            classification: $classification,
        );
    }

    public function dereference(
        string $schoolId,
        string $sessionId,
        string $payloadId,
        string $viewerAccountId,
        string $purpose,
    ): SourceCustodyDecision {
        TenantKey::assertColumn($this->tenant, $schoolId);

        return $this->custody->verifyDereferenceCustody(
            schoolId: $schoolId,
            sessionId: $sessionId,
            payloadId: $payloadId,
            viewerAccountId: $viewerAccountId,
            purpose: $purpose,
        );
    }

    public function invalidate(
        string $schoolId,
        string $sessionId,
        string $sourceRef,
        int $watermark,
        string $reason,
    ): SourceCustodyDecision {
        TenantKey::assertColumn($this->tenant, $schoolId);
        if ($watermark < 1) {
            throw new DomainException('ASYNC_SOURCE_WATERMARK_MUST_BE_POSITIVE');
        }

        return $this->custody->invalidateSource(
            schoolId: $schoolId,
            sessionId: $sessionId,
            sourceRef: $sourceRef,
            watermark: $watermark,
            reason: $reason,
        );
    }
}
