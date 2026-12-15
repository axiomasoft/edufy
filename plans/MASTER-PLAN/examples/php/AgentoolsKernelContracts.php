<?php

declare(strict_types=1);

namespace AgenTools\Contracts\MasterPlanReference;

/**
 * Reference PHP 8.4+ contracts mirroring Rust `agentools-core` (S01 §2, S02 §1).
 * ZERO Laravel, Chatom, Loqum, or product dependencies.
 */

enum AttemptKind: string
{
    case Model = 'model';
    case Tool = 'tool';
    case Publish = 'publish';
}

enum IdempotencyClass: string
{
    case ReadOnly = 'read_only';
    case Keyed = 'keyed';
    case NonIdempotent = 'non_idempotent';
}

enum RunPhaseKind: string
{
    case Queued = 'queued';
    case Running = 'running';
    case SuspendedApproval = 'suspended_approval';
    case SuspendedBudget = 'suspended_budget';
    case SuspendedReconciliation = 'suspended_reconciliation';
    case Publishing = 'publishing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}

enum CanonProfile: string
{
    case Rfc8785V1 = 'rfc8785-v1';
    case Legacy202609Escaped = 'legacy-2026-09-escaped';
    case Legacy202609Untagged = 'legacy-2026-09-untagged';
}

final readonly class DecisionError extends \DomainException
{
    /** Deterministic rejection ONLY — never carries `uncertain: bool`! */
    public function __construct(
        public string $errorCode,
        public string $phase,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : "{$errorCode} in {$phase}");
    }
}

interface HashProfileVerifier
{
    public const string HASH_DOMAIN_V1 = 'agentools/hash;alg=sha256;canon=rfc8785-v1';

    /** Compute new v1 domain-tagged RFC 8785 SHA-256 digest. */
    public function hashV1(string $tenantId, string $domain, mixed $payload): string;

    /**
     * Verify stored receipt hash strictly according to its `canon_profile`.
     * - `rfc8785-v1`: verifies ONLY under RFC 8785 (no fallback probing!).
     * - `legacy-2026-09-untagged`: rejects `{}`/`[]`/`{"0":...}` collapse as RECONCILIATION_REQUIRED,
     *   otherwise checks rfc8785-v1 then legacy-2026-09-escaped and pins first match in `agt_hash_verifications`.
     */
    public function verifyStored(
        string $recordRef,
        CanonProfile $storedProfile,
        string $expectedHash,
        string $tenantId,
        string $domain,
        mixed $payload,
        ?string $rawCanonicalBytes = null,
    ): CanonProfile;
}

interface ModelPort
{
    /**
     * Execute EXACTLY ONE physical model request for `$request['attempt_id']`.
     * ZERO hidden HTTP/SDK retries or silent truncation allowed!
     *
     * @param  array<string, mixed>  $request
     * @return array{
     *   status: 'completed'|'refused_before_send'|'uncertain_after_send',
     *   parts?: list<array<string, mixed>>,
     *   finish_reason?: string,
     *   provider_ref?: ?string,
     *   usage?: array<string, int|string>|null,
     *   error_code?: string,
     *   cause?: string
     * }
     */
    public function invokeOnce(array $request): array;
}
