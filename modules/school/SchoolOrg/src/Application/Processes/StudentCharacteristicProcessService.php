<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Processes;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use SchoolOrg\Application\Reports\InvalidAttendanceReport;
use SchoolOrg\Contracts\SchoolProcessAuthorityPort;
use SchoolOrg\Contracts\SchoolProcessPolicyPort;
use SchoolOrg\Domain\Models\ProcessAudit;
use SchoolOrg\Domain\Models\ProcessInstance;
use SchoolOrg\Domain\Models\ProcessVersion;

final readonly class StudentCharacteristicProcessService
{
    private const array FORBIDDEN_PAYLOAD_FIELDS = [
        'medical_diagnosis',
        'icd10_code',
        'psychiatric_conclusion',
        'raw_ai_transcript',
        'private_session_log',
        'third_party_personal_narrative',
        'other_student_names',
    ];

    public function __construct(
        private TenantContext $tenant,
        private SchoolProcessAuthorityPort $authority,
        private SchoolProcessPolicyPort $policies,
    ) {}

    /**
     * @param  array<string, mixed>  $audienceScope
     * @param  array<string, mixed>  $sourceBindings
     * @param  array<string, mixed>  $contentPayload
     */
    public function createCharacteristicDraft(
        string $operationId,
        string $actorId,
        string $schoolId,
        string $classId,
        string $studentId,
        string $templateKey,
        int $templateVersion,
        string $purpose,
        array $audienceScope,
        string $reviewerId,
        string $approverId,
        array $sourceBindings,
        array $contentPayload,
    ): ProcessInstance {
        $this->assertOutsideTransaction();

        $auth = $this->authority->authorizeProcessAction($actorId, $schoolId, 'student_characteristic', 'create', [
            'class_id' => $classId,
            'student_id' => $studentId,
            'purpose' => $purpose,
        ]);
        if (! ($auth['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($auth['reason'] ?? 'characteristic_create_forbidden'));
        }

        $policy = $this->policies->validateProcessPolicy(
            schoolId: $schoolId,
            processKind: 'student_characteristic',
            templateKey: $templateKey,
            templateVersion: $templateVersion,
            purpose: $purpose,
            audienceScope: $audienceScope,
        );
        if (! ($policy['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($policy['reason'] ?? 'characteristic_policy_rejected'));
        }

        $this->assertValidCharacteristicPayload($studentId, $sourceBindings, $contentPayload);
        $canonicalActor = (string) ($auth['canonical_actor_id'] ?? $actorId);
        $sourceSha = hash('sha256', json_encode($sourceBindings, JSON_THROW_ON_ERROR));
        $contentSha = hash('sha256', json_encode([$studentId, $purpose, $contentPayload, $sourceSha], JSON_THROW_ON_ERROR));

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $operationId,
            $canonicalActor,
            $schoolId,
            $classId,
            $studentId,
            $templateKey,
            $templateVersion,
            $policy,
            $purpose,
            $audienceScope,
            $reviewerId,
            $approverId,
            $sourceBindings,
            $contentPayload,
            $sourceSha,
            $contentSha,
        ): ProcessInstance {
            return DB::transaction(function () use (
                $operationId,
                $canonicalActor,
                $schoolId,
                $classId,
                $studentId,
                $templateKey,
                $templateVersion,
                $policy,
                $purpose,
                $audienceScope,
                $reviewerId,
                $approverId,
                $sourceBindings,
                $contentPayload,
                $sourceSha,
                $contentSha,
            ): ProcessInstance {
                $process = ProcessInstance::query()->create([
                    'school_id' => $schoolId,
                    'process_kind' => 'student_characteristic',
                    'template_key' => $templateKey,
                    'template_version' => $templateVersion,
                    'template_sha256' => $policy['template_sha256'],
                    'status' => 'draft',
                    'current_revision' => 1,
                    'class_id' => $classId,
                    'student_id' => $studentId,
                    'purpose' => $purpose,
                    'audience_scope' => $audienceScope,
                    'initiator_id' => $canonicalActor,
                    'author_id' => $canonicalActor,
                    'editor_ids' => [],
                    'responsible_staff_id' => $canonicalActor,
                    'reviewer_id' => $reviewerId,
                    'approver_id' => $approverId,
                    'source_bindings' => $sourceBindings,
                    'content_payload' => $contentPayload,
                    'content_sha256' => $contentSha,
                    'source_binding_sha256' => $sourceSha,
                    'hold_active' => (bool) ($policy['hold_active'] ?? false),
                ]);

                ProcessVersion::query()->create([
                    'school_id' => $schoolId,
                    'process_id' => $process->id,
                    'revision' => 1,
                    'status' => 'draft',
                    'predecessor_sha256' => null,
                    'content_sha256' => $contentSha,
                    'source_binding_sha256' => $sourceSha,
                    'template_sha256' => $policy['template_sha256'],
                    'content_payload' => $contentPayload,
                    'source_bindings' => $sourceBindings,
                    'author_id' => $canonicalActor,
                    'editor_ids' => [],
                ]);

                ProcessAudit::query()->create([
                    'school_id' => $schoolId,
                    'process_id' => $process->id,
                    'revision' => 1,
                    'operation_id' => $operationId,
                    'actor_id' => $canonicalActor,
                    'action' => 'create_characteristic',
                    'before_sha256' => null,
                    'after_sha256' => $contentSha,
                ]);

                return $process;
            });
        });
    }

    public function reviewCharacteristic(
        string $reviewerActorId,
        string $schoolId,
        string $processId,
        int $expectedRevision,
        string $expectedContentSha256,
        string $result,
    ): ProcessInstance {
        $this->assertOutsideTransaction();

        $auth = $this->authority->authorizeProcessAction($reviewerActorId, $schoolId, 'student_characteristic', 'review', [
            'process_id' => $processId,
        ]);
        if (! ($auth['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($auth['reason'] ?? 'characteristic_review_forbidden'));
        }
        $canonicalReviewer = (string) ($auth['canonical_actor_id'] ?? $reviewerActorId);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $canonicalReviewer,
            $processId,
            $expectedRevision,
            $expectedContentSha256,
            $result,
        ): ProcessInstance {
            return DB::transaction(function () use (
                $canonicalReviewer,
                $processId,
                $expectedRevision,
                $expectedContentSha256,
                $result,
            ): ProcessInstance {
                /** @var ProcessInstance $process */
                $process = ProcessInstance::query()->lockForUpdate()->findOrFail($processId);
                if ($process->current_revision !== $expectedRevision) {
                    throw new InvalidAttendanceReport('characteristic_revision_conflict');
                }
                if ($process->author_id === $canonicalReviewer) {
                    throw new InvalidAttendanceReport('characteristic_reviewer_cannot_be_author');
                }
                if ($process->content_sha256 !== $expectedContentSha256) {
                    throw new InvalidAttendanceReport('characteristic_content_hash_mismatch');
                }

                $process->status = $result === 'accepted' ? 'in_review' : 'draft';
                $process->review_decision = [
                    'actor_id' => $canonicalReviewer,
                    'result' => $result,
                    'content_sha256' => $process->content_sha256,
                ];
                $process->save();

                return $process;
            });
        });
    }

    public function approveCharacteristic(
        string $approverActorId,
        string $schoolId,
        string $processId,
        int $expectedRevision,
        string $expectedContentSha256,
        string $operationId,
    ): ProcessInstance {
        $this->assertOutsideTransaction();

        $auth = $this->authority->authorizeProcessAction($approverActorId, $schoolId, 'student_characteristic', 'approve', [
            'process_id' => $processId,
        ]);
        if (! ($auth['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($auth['reason'] ?? 'characteristic_approve_forbidden'));
        }
        $canonicalApprover = (string) ($auth['canonical_actor_id'] ?? $approverActorId);
        $mergedIds = array_values(array_unique([$canonicalApprover, ...($auth['merged_account_ids'] ?? [])]));

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use (
            $canonicalApprover,
            $mergedIds,
            $schoolId,
            $processId,
            $expectedRevision,
            $expectedContentSha256,
            $operationId,
        ): ProcessInstance {
            return DB::transaction(function () use (
                $canonicalApprover,
                $mergedIds,
                $schoolId,
                $processId,
                $expectedRevision,
                $expectedContentSha256,
                $operationId,
            ): ProcessInstance {
                /** @var ProcessInstance $process */
                $process = ProcessInstance::query()->lockForUpdate()->findOrFail($processId);
                if ($process->current_revision !== $expectedRevision) {
                    throw new InvalidAttendanceReport('characteristic_revision_conflict');
                }
                if (in_array($process->author_id, $mergedIds, true) || array_intersect($process->editor_ids, $mergedIds) !== []) {
                    throw new InvalidAttendanceReport('characteristic_approver_must_differ_from_author_and_editors');
                }
                if (($process->review_decision['result'] ?? '') !== 'accepted' || ($process->review_decision['content_sha256'] ?? '') !== $expectedContentSha256) {
                    throw new InvalidAttendanceReport('characteristic_requires_accepted_review_on_exact_content');
                }
                if ($process->content_sha256 !== $expectedContentSha256) {
                    throw new InvalidAttendanceReport('characteristic_content_hash_mismatch');
                }

                $process->status = 'approved';
                $process->approved_revision = $process->current_revision;
                $process->approval_receipt = [
                    'actor_id' => $canonicalApprover,
                    'operation_id' => $operationId,
                    'content_sha256' => $process->content_sha256,
                    'approved_at' => CarbonImmutable::now()->toIso8601String(),
                ];
                $process->save();

                ProcessAudit::query()->create([
                    'school_id' => $schoolId,
                    'process_id' => $process->id,
                    'revision' => $process->current_revision,
                    'operation_id' => $operationId,
                    'actor_id' => $canonicalApprover,
                    'action' => 'approve_characteristic',
                    'before_sha256' => $process->content_sha256,
                    'after_sha256' => $process->content_sha256,
                ]);

                return $process;
            });
        });
    }

    public function readForRecipient(
        string $recipientActorId,
        string $schoolId,
        string $processId,
    ): ProcessInstance {
        $this->assertOutsideTransaction();

        /** @var ProcessInstance $process */
        $process = $this->tenant->runFor(new TenantKey('school', $schoolId), fn () => ProcessInstance::query()->findOrFail($processId));
        if ($process->withdrawn || $process->status !== 'approved') {
            throw new InvalidAttendanceReport('characteristic_not_approved_or_withdrawn');
        }

        $visibility = $this->authority->authorizeRecipientVisibility(
            recipientId: $recipientActorId,
            studentId: (string) $process->student_id,
            schoolId: $schoolId,
            purpose: $process->purpose,
        );
        if (! ($visibility['allowed'] ?? false) || ! ($visibility['consent_verified'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($visibility['reason'] ?? 'recipient_visibility_or_consent_denied'));
        }

        return $process;
    }

    public function withdrawCharacteristic(
        string $actorId,
        string $schoolId,
        string $processId,
        string $reason,
        string $operationId,
    ): ProcessInstance {
        $this->assertOutsideTransaction();
        if (trim($reason) === '') {
            throw new InvalidAttendanceReport('withdraw_reason_required');
        }
        $auth = $this->authority->authorizeProcessAction($actorId, $schoolId, 'student_characteristic', 'withdraw', [
            'process_id' => $processId,
        ]);
        if (! ($auth['allowed'] ?? false)) {
            throw new InvalidAttendanceReport((string) ($auth['reason'] ?? 'characteristic_withdraw_forbidden'));
        }
        $canonicalActor = (string) ($auth['canonical_actor_id'] ?? $actorId);

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($canonicalActor, $schoolId, $processId, $reason, $operationId): ProcessInstance {
            return DB::transaction(function () use ($canonicalActor, $schoolId, $processId, $reason, $operationId): ProcessInstance {
                /** @var ProcessInstance $process */
                $process = ProcessInstance::query()->lockForUpdate()->findOrFail($processId);
                $process->withdrawn = true;
                $process->status = 'withdrawn';
                $process->save();

                ProcessAudit::query()->create([
                    'school_id' => $schoolId,
                    'process_id' => $process->id,
                    'revision' => $process->current_revision,
                    'operation_id' => $operationId,
                    'actor_id' => $canonicalActor,
                    'action' => 'withdraw_characteristic',
                    'reason' => $reason,
                    'before_sha256' => $process->content_sha256,
                    'after_sha256' => $process->content_sha256,
                ]);

                return $process;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $sourceBindings
     * @param  array<string, mixed>  $contentPayload
     */
    private function assertValidCharacteristicPayload(string $studentId, array $sourceBindings, array $contentPayload): void
    {
        if (($sourceBindings['student_id'] ?? $studentId) !== $studentId || ($contentPayload['student_id'] ?? $studentId) !== $studentId) {
            throw new InvalidAttendanceReport('student_characteristic_subject_mismatch');
        }
        $encoded = json_encode($contentPayload, JSON_THROW_ON_ERROR);
        foreach (self::FORBIDDEN_PAYLOAD_FIELDS as $field) {
            if (str_contains($encoded, '"'.$field.'"')) {
                throw new InvalidAttendanceReport("forbidden_characteristic_field:{$field}");
            }
        }
    }

    private function assertOutsideTransaction(): void
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('characteristic_external_io_inside_transaction_forbidden');
        }
    }
}
