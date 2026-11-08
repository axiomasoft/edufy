<?php

declare(strict_types=1);

namespace Government\Application\Vetting;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Government\Application\Ports\Identity\PlatformAdministratorDirectory;
use Government\Contracts\MinistryVettingProcess;
use Government\Contracts\VettingExecutionAdmissionPort;
use Government\Domain\Events\MinistryVerificationUpdated;
use Government\Domain\Events\MinistryVettingNotificationRequested;
use Government\Domain\Fsm\Guards\MinistryVettingGuard;
use Government\Domain\Fsm\Policies\MinistryVettingPolicy;
use Government\Domain\Models\MinistryStaffVerification;
use Government\Domain\Models\VettingApprovalIntent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Two-phase documentary applicant staging (submit/resubmit) and reviewer decision workflow (H01 / M1-M3).
 *
 * Execution order (outside SQL transactions):
 * 1. Authenticate trusted applicant ingress, canonical actor, and creation/applicant policy before sensitive reads or staging IO.
 * 2. Reserve/record durable applicant staging intent (operation A, prepare key P_stage, observed/target revision, input hash).
 * 3. Execute external attachment staging prepare/status outside SQL transactions using P_stage, exact file IDs, and expected revision.
 * 4. Revalidate canonical actor, applicant authority, and prepare freshness after staging IO.
 * 5. Atomically apply local verification state/revision transition, commit attachment binding, audit, and outbox in one SQL transaction.
 */
final readonly class DocumentaryReviewerAdmission
{
    public function __construct(
        private VettingClock $clock,
        private DocumentaryApplicantAuthorityPort $applicantAuthority,
        private DocumentaryAttachmentStagePort $attachmentStage,
        private MinistryVettingGuard $guard,
        private MinistryVettingPolicy $policy,
        private MinistryVettingProcess $process,
        private AuditPort $audit,
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
        private PlatformAdministratorDirectory $administrators,
        VettingExecutionAdmissionPort $executionAdmission,
    ) {
        $executionAdmission->requireExecution();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function submitDocumentary(
        string $operationId,
        string $credential,
        array $payload,
        ?\Closure $afterLocalWrite = null,
    ): array {
        $this->assertOutsideTransaction();
        if (! Str::isUuid($operationId)) {
            throw new InvalidArgumentException('Operation ID must be a valid UUID.');
        }

        // Step 1: Authenticate applicant ingress and enforce creation policy BEFORE sensitive reads or Files staging IO.
        $actor = $this->applicantAuthority->authenticateApplicant($credential, $operationId, 'government.vetting.submit', $this->clock);
        if ($actor->isReviewerOnly) {
            throw new AuthorizationException('applicant_authority_required: reviewer-only credential cannot authorize applicant submission.');
        }

        $basisFileId = $this->extractSingleBasisFileId($payload, requireNonNull: true);
        $normalizedPayload = [
            'user_id' => (string) ($payload['user_id'] ?? ''),
            'ministry_id' => (string) ($payload['ministry_id'] ?? ''),
            'basis_kind' => (string) ($payload['basis_kind'] ?? ''),
            'basis_reference' => is_string($payload['basis_reference'] ?? null) ? trim($payload['basis_reference']) : '',
            'basis_file_id' => $basisFileId,
            'requested_until' => (string) ($payload['requested_until'] ?? ''),
            'position' => isset($payload['position']) && $payload['position'] !== null ? (string) $payload['position'] : null,
        ];

        if (! $this->guard->basis($normalizedPayload)
            || ! Str::isUuid($normalizedPayload['user_id'])
            || ! Str::isUuid($normalizedPayload['ministry_id'])) {
            throw new InvalidArgumentException('Invalid documentary vetting submission basis.');
        }

        $adminIds = [];
        app(VettingOwnerReads::class)->run(function () use ($actor, $normalizedPayload, &$adminIds): void {
            if (! $this->policy->creation($actor->userId, $normalizedPayload)) {
                throw new AuthorizationException('applicant_authority_required: actor is not authorized to submit vetting for this subject/ministry.');
            }
            $adminIds = app(VettingOwnerReads::class)->administratorIds(fn (): array => $this->administrators->administratorIds());
        }, static fn (): null => null);

        // Step 2: Reserve/verify durable applicant staging intent in a short SQL transaction before Files IO.
        $prepareKey = $this->derivePrepareKey('submit', $operationId);
        $oldFileIds = [];
        $newFileIds = [$basisFileId];
        $inputHash = $this->computeInputHash(
            kind: 'submit',
            verificationId: null,
            actorId: $actor->userId,
            payload: $normalizedPayload,
            oldFileIds: $oldFileIds,
            newFileIds: $newFileIds,
            observedRevision: 0,
            targetRevision: 0,
        );
        $now = CarbonImmutable::createFromTimestampUTC((int) floor($this->clock->wallSeconds()));

        $intent = DB::transaction(function () use ($operationId, $actor, $normalizedPayload, $prepareKey, $oldFileIds, $newFileIds, $inputHash, $now): VettingApprovalIntent {
            $existing = VettingApprovalIntent::query()
                ->where('caller_service', 'identity')
                ->where('operation_id', $operationId)
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                if ($existing->input_hash !== $inputHash || $existing->actor_account_id !== $actor->userId) {
                    throw new LogicException('staging_intent_conflict: operation_id reused with different documentary basis, revision, or actor.');
                }

                return $existing;
            }

            if (MinistryStaffVerification::query()
                ->where('user_id', $normalizedPayload['user_id'])
                ->where('ministry_id', $normalizedPayload['ministry_id'])
                ->whereNotIn('status', ['approved', 'rejected', 'withdrawn'])
                ->exists()) {
                throw new LogicException('nonterminal_verification_exists: an active verification already exists for this user and ministry.');
            }

            $provisionalId = (string) Str::uuid7();

            return VettingApprovalIntent::query()->create([
                'caller_service' => 'identity',
                'operation_id' => $operationId,
                'actor_account_id' => $actor->userId,
                'verification_id' => $provisionalId,
                'ministry_id' => $normalizedPayload['ministry_id'],
                'basis_revision' => 0,
                'file_version_ids' => $newFileIds,
                'input_hash' => $inputHash,
                'prepared_operation_id' => $prepareKey,
                'prepare_input_hash' => $inputHash,
                'state' => 'prepare_unknown',
                'expires_at' => null,
                'retain_until' => $now->addDays(31),
                'created_at' => $now,
                'updated_at' => $now,
                'snapshot' => [
                    'kind' => 'applicant_submit',
                    'prepare_key' => $prepareKey,
                    'verification_id' => $provisionalId,
                    'payload' => $normalizedPayload,
                    'old_file_ids' => $oldFileIds,
                    'new_file_ids' => $newFileIds,
                    'observed_revision' => 0,
                    'target_revision' => 0,
                ],
                'approval' => [
                    'kind' => 'applicant_submit',
                    'prepare_key' => $prepareKey,
                ],
            ]);
        });

        if ($intent->state === 'approved') {
            return [
                'operation_id' => $operationId,
                'prepare_key' => $prepareKey,
                'verification_id' => $intent->verification_id,
                'status' => 'submitted',
                'basis_revision' => 0,
                'replayed' => true,
            ];
        }

        $verificationId = (string) $intent->verification_id;

        // Step 3: External attachment staging prepare/status outside SQL transactions.
        $prepared = $this->stageOutsideTransaction(
            intent: $intent,
            prepareKey: $prepareKey,
            actorId: $actor->userId,
            verificationId: $verificationId,
            ministryId: $normalizedPayload['ministry_id'],
            oldFileIds: $oldFileIds,
            newFileIds: $newFileIds,
            expectedRevision: 0,
        );

        // Step 4: Revalidate canonical actor, applicant authority, and prepare freshness after staging IO.
        $revalidated = $this->applicantAuthority->revalidateApplicant($credential, $actor, $operationId, 'government.vetting.submit', $this->clock);
        if ($revalidated->userId !== $actor->userId || $revalidated->isReviewerOnly) {
            throw new AuthorizationException('applicant_authority_revoked: applicant identity or role changed during staging IO.');
        }
        app(VettingOwnerReads::class)->run(function () use ($revalidated, $normalizedPayload): void {
            if (! $this->policy->creation($revalidated->userId, $normalizedPayload)) {
                throw new AuthorizationException('applicant_authority_revoked: creation authority was revoked during staging IO.');
            }
        }, static fn (): null => null);
        if ($prepared->expiresAt <= (int) floor($this->clock->wallSeconds())) {
            $this->transitionIntentState($operationId, 'expired', CarbonImmutable::createFromTimestampUTC($prepared->expiresAt));
            throw new LogicException('staging_prepare_expired: attachment preparation expired before local commit.');
        }

        // Step 5: Atomic local creation, K2 binding commit, audit, and outbox in one SQL transaction.
        DB::transaction(function () use ($operationId, $verificationId, $actor, $normalizedPayload, $prepareKey, $inputHash, $adminIds, $afterLocalWrite): void {
            $lockedIntent = VettingApprovalIntent::query()
                ->where('caller_service', 'identity')
                ->where('operation_id', $operationId)
                ->lockForUpdate()
                ->firstOrFail();
            if ($lockedIntent->input_hash !== $inputHash) {
                throw new LogicException('staging_intent_conflict: intent input hash changed before commit.');
            }
            if ($lockedIntent->state === 'approved') {
                return;
            }
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
                'gov-vetting:'.$normalizedPayload['user_id'].':'.$normalizedPayload['ministry_id'],
            ]);
            if (MinistryStaffVerification::query()
                ->where('user_id', $normalizedPayload['user_id'])
                ->where('ministry_id', $normalizedPayload['ministry_id'])
                ->whereNotIn('status', ['approved', 'rejected', 'withdrawn'])
                ->exists()) {
                throw new LogicException('nonterminal_verification_exists: concurrent verification created during staging IO.');
            }

            $verification = new MinistryStaffVerification;
            $verification->forceFill([
                'id' => $verificationId,
                'user_id' => $normalizedPayload['user_id'],
                'ministry_id' => $normalizedPayload['ministry_id'],
                'submitted_by' => $actor->userId,
                'status' => 'submitted',
                'basis_revision' => 0,
                'basis_kind' => $normalizedPayload['basis_kind'],
                'basis_reference' => $normalizedPayload['basis_reference'],
                'basis_file_id' => $normalizedPayload['basis_file_id'],
                'requested_until' => $normalizedPayload['requested_until'],
                'position' => $normalizedPayload['position'],
                'submitted_at' => CarbonImmutable::createFromTimestampUTC((int) floor($this->clock->wallSeconds())),
                'prescreen_completed' => false,
                'request_id' => null,
                'case_id' => null,
                'basis_verified_at' => null,
                'basis_verified_offline' => false,
                'reviewed_by' => null,
                'review_notes' => null,
                'resolved_at' => null,
            ])->save();

            $this->attachmentStage->commitBinding(
                actorId: $actor->userId,
                verificationId: $verificationId,
                ministryId: $normalizedPayload['ministry_id'],
                prepareKey: $prepareKey,
                expectedRevision: 0,
                requestHash: $inputHash,
            );

            $this->recordSubmissionEffects($verification, $actor->userId, 'gov_vetting.submitted', $adminIds);
            $this->transitionIntentState($operationId, 'approved');

            if ($afterLocalWrite !== null) {
                $afterLocalWrite($verification);
            }
        });

        return [
            'operation_id' => $operationId,
            'prepare_key' => $prepareKey,
            'verification_id' => $verificationId,
            'status' => 'submitted',
            'basis_revision' => 0,
            'replayed' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function resubmitDocumentary(
        string $operationId,
        string $verificationId,
        string $credential,
        array $payload,
        ?\Closure $afterLocalWrite = null,
    ): array {
        $this->assertOutsideTransaction();
        if (! Str::isUuid($operationId) || ! Str::isUuid($verificationId)) {
            throw new InvalidArgumentException('Operation ID and Verification ID must be valid UUIDs.');
        }

        // Step 1: Authenticate applicant ingress and enforce candidate-only applicant policy BEFORE staging IO.
        $actor = $this->applicantAuthority->authenticateApplicant($credential, $operationId, 'government.vetting.resubmit', $this->clock);
        if ($actor->isReviewerOnly) {
            throw new AuthorizationException('applicant_authority_required: reviewer-only credential cannot authorize applicant resubmission.');
        }

        $newBasisFileId = $this->extractSingleBasisFileId($payload, requireNonNull: false);
        $observed = MinistryStaffVerification::query()->findOrFail($verificationId);
        if (! $this->policy->applicant($actor->userId, $observed->attributesToArray())) {
            throw new AuthorizationException('applicant_authority_required: only the candidate may resubmit a vetting request.');
        }

        $normalizedPayload = [
            'basis_kind' => (string) ($payload['basis_kind'] ?? ''),
            'basis_reference' => is_string($payload['basis_reference'] ?? null) ? trim($payload['basis_reference']) : '',
            'basis_file_id' => $newBasisFileId,
            'requested_until' => (string) ($payload['requested_until'] ?? ''),
            'position' => isset($payload['position']) && $payload['position'] !== null ? (string) $payload['position'] : null,
        ];
        if (! $this->guard->basis($normalizedPayload)) {
            throw new InvalidArgumentException('Invalid documentary vetting resubmission basis.');
        }

        $prepareKey = $this->derivePrepareKey('resubmit', $operationId);
        $existingIntent = VettingApprovalIntent::query()
            ->where('caller_service', 'identity')
            ->where('operation_id', $operationId)
            ->first();
        if ($existingIntent !== null && $existingIntent->state === 'approved') {
            $snapshot = is_array($existingIntent->snapshot) ? $existingIntent->snapshot : [];
            $oldFileIds = $snapshot['old_file_ids'] ?? [];
            $newFileIds = $newBasisFileId === null ? [] : [$newBasisFileId];
            $observedRev = (int) ($snapshot['observed_revision'] ?? 0);
            $targetRev = (int) ($snapshot['target_revision'] ?? $existingIntent->basis_revision);
            $expectedHash = $this->computeInputHash(
                kind: 'resubmit',
                verificationId: $verificationId,
                actorId: $actor->userId,
                payload: $normalizedPayload,
                oldFileIds: $oldFileIds,
                newFileIds: $newFileIds,
                observedRevision: $observedRev,
                targetRevision: $targetRev,
            );
            if ($existingIntent->input_hash !== $expectedHash || $existingIntent->actor_account_id !== $actor->userId) {
                throw new LogicException('staging_intent_conflict: committed operation_id reused with different documentary basis, revision, or actor.');
            }

            return [
                'operation_id' => $operationId,
                'prepare_key' => $prepareKey,
                'verification_id' => $verificationId,
                'status' => 'submitted',
                'basis_revision' => (int) $existingIntent->basis_revision,
                'replayed' => true,
            ];
        }

        if ($observed->status !== 'changes_requested') {
            throw new LogicException('resubmit_requires_changes_requested_state: verification is not in changes_requested state.');
        }

        $oldFileIds = $observed->basis_file_id === null ? [] : [(string) $observed->basis_file_id];
        $newFileIds = $newBasisFileId === null ? [] : [$newBasisFileId];
        if ($oldFileIds === [] && $newFileIds === []) {
            throw new InvalidArgumentException('Documentary resubmit requires an existing or new basis file.');
        }

        $observedRevision = (int) $observed->basis_revision;
        $targetRevision = $observedRevision + 1;
        $inputHash = $this->computeInputHash(
            kind: 'resubmit',
            verificationId: $verificationId,
            actorId: $actor->userId,
            payload: $normalizedPayload,
            oldFileIds: $oldFileIds,
            newFileIds: $newFileIds,
            observedRevision: $observedRevision,
            targetRevision: $targetRevision,
        );

        $adminIds = [];
        app(VettingOwnerReads::class)->run(function () use (&$adminIds): void {
            $adminIds = app(VettingOwnerReads::class)->administratorIds(fn (): array => $this->administrators->administratorIds());
        }, static fn (): null => null);
        $now = CarbonImmutable::createFromTimestampUTC((int) floor($this->clock->wallSeconds()));

        // Step 2: Reserve/verify durable applicant staging intent in a short SQL transaction before Files IO.
        $intent = DB::transaction(function () use (
            $operationId,
            $verificationId,
            $actor,
            $observed,
            $normalizedPayload,
            $prepareKey,
            $oldFileIds,
            $newFileIds,
            $observedRevision,
            $targetRevision,
            $inputHash,
            $now
        ): VettingApprovalIntent {
            $existing = VettingApprovalIntent::query()
                ->where('caller_service', 'identity')
                ->where('operation_id', $operationId)
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                if ($existing->input_hash !== $inputHash
                    || $existing->verification_id !== $verificationId
                    || $existing->actor_account_id !== $actor->userId
                    || (int) $existing->basis_revision !== $targetRevision) {
                    throw new LogicException('staging_intent_conflict: operation_id reused with different documentary basis, revision, or actor.');
                }

                return $existing;
            }

            $fileVersionIds = $newFileIds !== [] ? $newFileIds : $oldFileIds;

            return VettingApprovalIntent::query()->create([
                'caller_service' => 'identity',
                'operation_id' => $operationId,
                'actor_account_id' => $actor->userId,
                'verification_id' => $verificationId,
                'ministry_id' => (string) $observed->ministry_id,
                'basis_revision' => $targetRevision,
                'file_version_ids' => $fileVersionIds,
                'input_hash' => $inputHash,
                'prepared_operation_id' => $prepareKey,
                'prepare_input_hash' => $inputHash,
                'state' => 'prepare_unknown',
                'expires_at' => null,
                'retain_until' => $now->addDays(31),
                'created_at' => $now,
                'updated_at' => $now,
                'snapshot' => [
                    'kind' => 'applicant_resubmit',
                    'prepare_key' => $prepareKey,
                    'verification_id' => $verificationId,
                    'payload' => $normalizedPayload,
                    'old_file_ids' => $oldFileIds,
                    'new_file_ids' => $newFileIds,
                    'observed_revision' => $observedRevision,
                    'target_revision' => $targetRevision,
                ],
                'approval' => [
                    'kind' => 'applicant_resubmit',
                    'prepare_key' => $prepareKey,
                ],
            ]);
        });

        // Step 3: External attachment staging prepare/status outside SQL transactions.
        $prepared = $this->stageOutsideTransaction(
            intent: $intent,
            prepareKey: $prepareKey,
            actorId: $actor->userId,
            verificationId: $verificationId,
            ministryId: (string) $observed->ministry_id,
            oldFileIds: $oldFileIds,
            newFileIds: $newFileIds,
            expectedRevision: $targetRevision,
        );

        // Step 4: Revalidate canonical actor, applicant authority, and prepare freshness after staging IO.
        $revalidated = $this->applicantAuthority->revalidateApplicant($credential, $actor, $operationId, 'government.vetting.resubmit', $this->clock);
        if ($revalidated->userId !== $actor->userId || $revalidated->isReviewerOnly) {
            throw new AuthorizationException('applicant_authority_revoked: applicant identity changed during staging IO.');
        }
        if (! $this->policy->applicant($revalidated->userId, $observed->attributesToArray())) {
            throw new AuthorizationException('applicant_authority_revoked: applicant policy failed after staging IO.');
        }
        if ($prepared->expiresAt <= (int) floor($this->clock->wallSeconds())) {
            $this->transitionIntentState($operationId, 'expired', CarbonImmutable::createFromTimestampUTC($prepared->expiresAt));
            throw new LogicException('staging_prepare_expired: attachment preparation expired before local commit.');
        }

        // Step 5: Atomic local resubmit transition, revision increment, prescreen/reviewer reset, K2 commit, audit, and outbox.
        app(VettingOwnerReads::class)->run(function () use (&$adminIds): void {
            $adminIds = app(VettingOwnerReads::class)->administratorIds(fn (): array => $this->administrators->administratorIds());
        }, function () use (
            $operationId,
            $verificationId,
            $actor,
            $normalizedPayload,
            $prepareKey,
            $observed,
            $observedRevision,
            $targetRevision,
            $inputHash,
            $afterLocalWrite
        ): void {
            DB::transaction(function () use (
                $operationId,
                $verificationId,
                $actor,
                $normalizedPayload,
                $prepareKey,
                $observed,
                $observedRevision,
                $targetRevision,
                $inputHash,
                $afterLocalWrite
            ): void {
                $lockedIntent = VettingApprovalIntent::query()
                    ->where('caller_service', 'identity')
                    ->where('operation_id', $operationId)
                    ->lockForUpdate()
                    ->firstOrFail();
                if ($lockedIntent->input_hash !== $inputHash) {
                    throw new LogicException('staging_intent_conflict: intent input hash changed before commit.');
                }
                if ($lockedIntent->state === 'approved') {
                    return;
                }

                $current = MinistryStaffVerification::query()->lockForUpdate()->findOrFail($verificationId);
                if ($current->status !== 'changes_requested'
                    || (int) $current->basis_revision !== $observedRevision
                    || $current->basis_file_id !== $observed->basis_file_id) {
                    $this->transitionIntentState($operationId, 'conflict');
                    throw new LogicException('concurrent_basis_revision_conflict: verification state or basis_revision changed during staging IO.');
                }

                // Supersede any lingering uncommitted reviewer approval intents for old revisions <= observedRevision.
                VettingApprovalIntent::query()
                    ->where('verification_id', $verificationId)
                    ->where('operation_id', '!=', $operationId)
                    ->where('basis_revision', '<=', $observedRevision)
                    ->whereIn('state', ['prepare_unknown', 'prepared'])
                    ->update([
                        'state' => 'conflict',
                        'updated_at' => CarbonImmutable::createFromTimestampUTC((int) floor($this->clock->wallSeconds())),
                    ]);

                app(StateMachinePort::class)->fire(
                    edge: 'gov_vetting.resubmit',
                    subjectType: 'gov_vetting',
                    subjectId: $verificationId,
                    actorId: $actor->userId,
                    payload: [
                        ...$normalizedPayload,
                        '_actor_id' => $actor->userId,
                        '_staged_documentary' => true,
                    ],
                );
                $current->refresh();

                $this->attachmentStage->commitBinding(
                    actorId: $actor->userId,
                    verificationId: $verificationId,
                    ministryId: (string) $current->ministry_id,
                    prepareKey: $prepareKey,
                    expectedRevision: $targetRevision,
                    requestHash: $inputHash,
                );

                $this->audit->write(new AuditRecord(
                    action: 'gov_vetting.resubmitted',
                    actorId: $actor->userId,
                    actorRole: 'applicant',
                    panel: 'platform',
                    accessKind: 'write',
                    objectType: 'idt_ministry_staff_verifications',
                    objectId: $current->id,
                    scopeType: 'ministry',
                    scopeId: (string) $current->ministry_id,
                    payload: [
                        'basis_revision' => (int) $current->basis_revision,
                        'basis_file_id' => $current->basis_file_id,
                        'status' => 'submitted',
                    ],
                ));
                $this->transitionIntentState($operationId, 'approved');

                if ($afterLocalWrite !== null) {
                    $afterLocalWrite($current);
                }
            });
        });

        return [
            'operation_id' => $operationId,
            'prepare_key' => $prepareKey,
            'verification_id' => $verificationId,
            'status' => 'submitted',
            'basis_revision' => $targetRevision,
            'replayed' => false,
        ];
    }

    /**
     * @param  list<string>  $oldFileIds
     * @param  list<string>  $newFileIds
     */
    private function stageOutsideTransaction(
        VettingApprovalIntent $intent,
        string $prepareKey,
        string $actorId,
        string $verificationId,
        string $ministryId,
        array $oldFileIds,
        array $newFileIds,
        int $expectedRevision,
    ): PreparedAttachmentInput {
        $this->assertOutsideTransaction();
        $operationId = (string) $intent->operation_id;

        $stageStatus = $this->attachmentStage->status(
            prepareKey: $prepareKey,
            actorId: $actorId,
            verificationId: $verificationId,
            ministryId: $ministryId,
            oldFileIds: $oldFileIds,
            newFileIds: $newFileIds,
            expectedRevision: $expectedRevision,
            clock: $this->clock,
        );

        $prepared = match ($stageStatus['status']) {
            'absent' => $this->attachmentStage->prepare(
                prepareKey: $prepareKey,
                actorId: $actorId,
                verificationId: $verificationId,
                ministryId: $ministryId,
                oldFileIds: $oldFileIds,
                newFileIds: $newFileIds,
                expectedRevision: $expectedRevision,
                clock: $this->clock,
            ),
            'prepared' => $stageStatus['attachment'] ?? throw new LogicException('Prepared status missing attachment payload.'),
            'in_progress' => (function (): never {
                throw new RuntimeException('staging_prepare_in_progress: external attachment staging is still in progress.');
            })(),
            'consumed' => (function () use ($operationId): never {
                $this->transitionIntentState($operationId, 'conflict');
                throw new LogicException('staging_prepare_consumed_without_local_commit: external prepare was consumed without local commit.');
            })(),
            'expired' => (function () use ($operationId): never {
                $this->transitionIntentState($operationId, 'expired', CarbonImmutable::createFromTimestampUTC((int) floor($this->clock->wallSeconds())));
                throw new LogicException('staging_prepare_expired: external attachment staging expired.');
            })(),
            default => throw new LogicException('Unknown external attachment staging status.'),
        };

        if ($prepared->revision !== $expectedRevision || $prepared->operationId !== $prepareKey) {
            $this->transitionIntentState($operationId, 'conflict');
            throw new LogicException('staging_prepare_mismatch: prepared attachment revision or prepare key does not match intent.');
        }
        if ($prepared->expiresAt <= (int) floor($this->clock->wallSeconds())) {
            $this->transitionIntentState($operationId, 'expired', CarbonImmutable::createFromTimestampUTC($prepared->expiresAt));
            throw new LogicException('staging_prepare_metadata: prepared attachment already expired.');
        }

        $this->transitionIntentState(
            $operationId,
            'prepared',
            CarbonImmutable::createFromTimestampUTC($prepared->expiresAt),
        );

        return $prepared;
    }

    private function transitionIntentState(string $operationId, string $state, ?CarbonImmutable $expiresAt = null): void
    {
        $row = VettingApprovalIntent::query()
            ->where('caller_service', 'identity')
            ->where('operation_id', $operationId)
            ->first();
        if ($row === null || $row->state === $state) {
            return;
        }
        $updates = [
            'state' => $state,
            'updated_at' => CarbonImmutable::createFromTimestampUTC((int) floor($this->clock->wallSeconds())),
        ];
        if ($row->expires_at === null && $expiresAt !== null) {
            $updates['expires_at'] = $expiresAt;
        }
        VettingApprovalIntent::query()
            ->where('caller_service', 'identity')
            ->where('operation_id', $operationId)
            ->update($updates);
    }

    /**
     * @param  list<string>  $adminIds
     */
    private function recordSubmissionEffects(
        MinistryStaffVerification $verification,
        string $actorId,
        string $auditAction,
        array $adminIds,
    ): void {
        $this->audit->write(new AuditRecord(
            action: $auditAction,
            actorId: $actorId,
            actorRole: $actorId === $verification->user_id ? 'applicant' : 'ministry_staff',
            panel: 'platform',
            accessKind: 'write',
            objectType: 'idt_ministry_staff_verifications',
            objectId: $verification->id,
            scopeType: 'ministry',
            scopeId: (string) $verification->ministry_id,
            payload: [
                'basis_revision' => (int) $verification->basis_revision,
                'basis_file_id' => $verification->basis_file_id,
                'status' => 'submitted',
            ],
        ));

        $this->events->publish(new MinistryVerificationUpdated(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: [
                'user_id' => (string) $verification->user_id,
                'ministry_id' => (string) $verification->ministry_id,
                'verification_id' => $verification->id,
                'status' => 'submitted',
            ],
            actor: ['type' => 'user', 'id' => $actorId],
        ));

        $recipients = array_values(array_unique([$verification->user_id, ...$adminIds]));
        foreach ($recipients as $recipientId) {
            $this->events->publish(new MinistryVettingNotificationRequested(
                tenant: $this->tenant,
                registry: $this->registry,
                payload: [
                    'user_id' => $recipientId,
                    'ministry_id' => (string) $verification->ministry_id,
                    'verification_id' => $verification->id,
                    'status' => 'submitted',
                ],
            ));
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractSingleBasisFileId(array $payload, bool $requireNonNull): ?string
    {
        if (isset($payload['basis_file_ids'])) {
            if (! is_array($payload['basis_file_ids']) || count($payload['basis_file_ids']) > 1) {
                throw new InvalidArgumentException('Documentary vetting basis accepts at most one file.');
            }
            $candidate = $payload['basis_file_ids'][0] ?? null;
        } else {
            $candidate = $payload['basis_file_id'] ?? null;
        }

        if ($candidate === null) {
            if ($requireNonNull) {
                throw new InvalidArgumentException('Documentary submission requires a basis_file_id.');
            }

            return null;
        }

        if (! is_string($candidate) || ! Str::isUuid($candidate)) {
            throw new InvalidArgumentException('basis_file_id must be a valid UUID.');
        }

        return $candidate;
    }

    private function derivePrepareKey(string $kind, string $operationId): string
    {
        $hash = hash('sha256', 'government.vetting.stage:'.$kind.':'.$operationId);

        return sprintf(
            '%s-%s-4%s-a%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            substr($hash, 17, 3),
            substr($hash, 20, 12),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $oldFileIds
     * @param  list<string>  $newFileIds
     */
    private function computeInputHash(
        string $kind,
        ?string $verificationId,
        string $actorId,
        array $payload,
        array $oldFileIds,
        array $newFileIds,
        int $observedRevision,
        int $targetRevision,
    ): string {
        return hash('sha256', json_encode([
            'kind' => $kind,
            'verification_id' => $verificationId,
            'actor_id' => $actorId,
            'payload' => $payload,
            'old_file_ids' => $oldFileIds,
            'new_file_ids' => $newFileIds,
            'observed_revision' => $observedRevision,
            'target_revision' => $targetRevision,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Documentary applicant admission must run outside a SQL transaction.');
        }
    }
}
