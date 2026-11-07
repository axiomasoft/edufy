<?php

declare(strict_types=1);

namespace Government\Tests\Support;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Government\Application\Vetting\ApplicantActorContext;
use Government\Application\Vetting\DocumentaryApplicantAuthorityPort;
use Government\Application\Vetting\DocumentaryAttachmentStagePort;
use Government\Application\Vetting\PreparedAttachmentInput;
use Government\Application\Vetting\VettingClock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * EXPLICIT SYNTHETIC M1-M3 applicant authority and attachment staging witness for DocumentaryReviewerAdmission tests (H01).
 */
final class SyntheticDocumentaryVettingWitness implements DocumentaryApplicantAuthorityPort, DocumentaryAttachmentStagePort
{
    /** @var array<string, array{user_id: string, session_id: string, jti: string, expires_at: int, is_reviewer_only: bool, revoked: bool}> */
    private array $credentials = [];

    /** @var array<string, array{file_id: string, ministry_id: string, version_id: string, status: 'accepted'|'pending'|'deleted'}> */
    private array $files = [];

    /** @var array<string, array{status: 'absent'|'in_progress'|'prepared'|'consumed'|'expired', attachment: ?PreparedAttachmentInput, actor_id: string, verification_id: string, old_files: list<string>, new_files: list<string>, revision: int}> */
    private array $preparations = [];

    public int $prepareCalls = 0;

    public int $statusCalls = 0;

    public int $commitCalls = 0;

    public ?\Closure $onPrepare = null;

    public ?\Closure $onRevalidate = null;

    public function issueCredential(
        string $userId,
        VettingClock $clock,
        bool $isReviewerOnly = false,
        int $ttlSeconds = 300,
    ): string {
        $token = 'synthetic-applicant-'.bin2hex(random_bytes(12));
        $this->credentials[$token] = [
            'user_id' => $userId,
            'session_id' => (string) Str::uuid7(),
            'jti' => (string) Str::uuid7(),
            'expires_at' => (int) floor($clock->wallSeconds()) + $ttlSeconds,
            'is_reviewer_only' => $isReviewerOnly,
            'revoked' => false,
        ];

        return $token;
    }

    public function revokeCredential(string $credential): void
    {
        if (isset($this->credentials[$credential])) {
            $this->credentials[$credential]['revoked'] = true;
        }
    }

    public function registerFile(string $fileId, string $ministryId, string $status = 'accepted', ?string $versionId = null): string
    {
        $resolvedVersionId = $versionId ?? (string) Str::uuid7();
        $this->files[$fileId] = [
            'file_id' => $fileId,
            'ministry_id' => $ministryId,
            'version_id' => $resolvedVersionId,
            'status' => $status,
        ];

        return $resolvedVersionId;
    }

    public function forcePrepareState(
        string $prepareKey,
        string $status,
        ?PreparedAttachmentInput $attachment = null,
    ): void {
        $this->preparations[$prepareKey] = [
            'status' => $status,
            'attachment' => $attachment,
            'actor_id' => '',
            'verification_id' => '',
            'old_files' => [],
            'new_files' => [],
            'revision' => 0,
        ];
    }

    public function authenticateApplicant(
        string $credential,
        string $operationId,
        string $purpose,
        VettingClock $clock,
    ): ApplicantActorContext {
        if (DB::getFacadeApplication()?->bound('db') === true && DB::transactionLevel() !== 0) {
            throw new LogicException('Applicant authentication must run outside a SQL transaction.');
        }
        $now = (int) floor($clock->wallSeconds());
        $record = $this->credentials[$credential] ?? null;
        if ($record === null || $record['revoked'] || $record['expires_at'] <= $now) {
            throw new AuthorizationException('applicant_unauthenticated: invalid, revoked, or expired applicant credential.');
        }

        return new ApplicantActorContext(
            userId: $record['user_id'],
            sessionId: $record['session_id'],
            credentialJti: $record['jti'],
            credentialExpiresAt: $record['expires_at'],
            observedAt: $now,
            isReviewerOnly: $record['is_reviewer_only'],
        );
    }

    public function revalidateApplicant(
        string $credential,
        ApplicantActorContext $initial,
        string $operationId,
        string $purpose,
        VettingClock $clock,
    ): ApplicantActorContext {
        if (DB::getFacadeApplication()?->bound('db') === true && DB::transactionLevel() !== 0) {
            throw new LogicException('Applicant revalidation must run outside a SQL transaction.');
        }
        if ($this->onRevalidate !== null) {
            ($this->onRevalidate)($this, $credential, $initial);
        }

        return $this->authenticateApplicant($credential, $operationId, $purpose, $clock);
    }

    public function status(
        string $prepareKey,
        string $actorId,
        string $verificationId,
        string $ministryId,
        array $oldFileIds,
        array $newFileIds,
        int $expectedRevision,
        VettingClock $clock,
    ): array {
        if (DB::getFacadeApplication()?->bound('db') === true && DB::transactionLevel() !== 0) {
            throw new LogicException('Attachment status IO must run outside a SQL transaction.');
        }
        $this->statusCalls++;
        if (! isset($this->preparations[$prepareKey])) {
            return [
                'status' => 'absent',
                'attachment' => null,
            ];
        }

        $entry = $this->preparations[$prepareKey];
        if ($entry['status'] === 'prepared' && $entry['attachment'] !== null) {
            if ($entry['actor_id'] !== '' && (
                $entry['actor_id'] !== $actorId
                || $entry['verification_id'] !== $verificationId
                || $entry['old_files'] !== $oldFileIds
                || $entry['new_files'] !== $newFileIds
                || $entry['revision'] !== $expectedRevision
            )) {
                throw new LogicException('staging_prepare_conflict: prepareKey reused with different parameters.');
            }
            if ($entry['attachment']->expiresAt <= (int) floor($clock->wallSeconds())) {
                $this->preparations[$prepareKey]['status'] = 'expired';

                return [
                    'status' => 'expired',
                    'attachment' => $entry['attachment'],
                ];
            }
        }

        return [
            'status' => $entry['status'],
            'attachment' => $entry['attachment'],
        ];
    }

    public function prepare(
        string $prepareKey,
        string $actorId,
        string $verificationId,
        string $ministryId,
        array $oldFileIds,
        array $newFileIds,
        int $expectedRevision,
        VettingClock $clock,
    ): PreparedAttachmentInput {
        if (DB::getFacadeApplication()?->bound('db') === true && DB::transactionLevel() !== 0) {
            throw new LogicException('Attachment prepare IO must run outside a SQL transaction.');
        }
        $this->prepareCalls++;
        if ($this->onPrepare !== null) {
            ($this->onPrepare)($this, $prepareKey);
        }

        $versionIds = [];
        foreach ($newFileIds as $fileId) {
            $file = $this->files[$fileId] ?? null;
            if ($file === null || $file['status'] !== 'accepted' || $file['ministry_id'] !== $ministryId) {
                throw new LogicException("file_not_stageable: file {$fileId} is missing, not accepted, or belongs to a foreign ministry.");
            }
            $versionIds[] = $file['version_id'];
        }
        if ($versionIds === []) {
            // Fileless replacement removal (e.g., replacing an old file with empty set []) records a tombstone version UUID.
            $versionIds[] = '01920000-0000-7000-8000-000000000000';
        }

        $attachment = new PreparedAttachmentInput(
            operationId: $prepareKey,
            fileVersionIds: $versionIds,
            revision: $expectedRevision,
            expiresAt: (int) floor($clock->wallSeconds()) + 120,
        );

        $this->preparations[$prepareKey] = [
            'status' => 'prepared',
            'attachment' => $attachment,
            'actor_id' => $actorId,
            'verification_id' => $verificationId,
            'old_files' => $oldFileIds,
            'new_files' => $newFileIds,
            'revision' => $expectedRevision,
        ];

        return $attachment;
    }

    public function commitBinding(
        string $actorId,
        string $verificationId,
        string $ministryId,
        string $prepareKey,
        int $expectedRevision,
        string $requestHash,
    ): void {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Attachment binding commit requires an active local SQL transaction.');
        }
        $this->commitCalls++;
        $entry = $this->preparations[$prepareKey] ?? null;
        if ($entry === null || $entry['status'] !== 'prepared' || $entry['revision'] !== $expectedRevision) {
            throw new LogicException('staging_binding_invalid: cannot commit an unprepared or mismatched attachment stage.');
        }

        // Persist the K2 binding receipt in carrier_audit inside the caller's PostgreSQL transaction so rollback restores it atomically!
        if (DB::getFacadeApplication()?->bound(AuditPort::class) === true) {
            app(AuditPort::class)->write(new AuditRecord(
                action: 'k2.applicant_staging',
                actorId: $actorId,
                actorRole: $prepareKey,
                panel: 'platform',
                accessKind: 'write',
                objectType: 'ministry_staff_verification',
                objectId: $verificationId,
                scopeType: 'ministry',
                scopeId: $ministryId,
                payload: [
                    'request_hash' => $requestHash,
                    'prepare_key' => $prepareKey,
                    'object_id' => $verificationId,
                    'basis_revision' => $expectedRevision,
                    'file_version_ids' => $entry['attachment']?->fileVersionIds ?? [],
                    'result' => 'staged',
                ],
            ));
        }
    }
}
