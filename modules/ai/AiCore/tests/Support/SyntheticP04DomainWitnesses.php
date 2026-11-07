<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AgenToolsPlatform\Core\Profiles\SessionPin;
use AgenToolsPlatform\Core\Profiles\UseBoundary;
use AiCore\Contracts\Lessons\CompleteSolutionPolicyPort;
use AiCore\Contracts\Lessons\LessonAssignmentSourcePort;
use AiCore\Contracts\Lessons\LessonPackProducerPort;
use AiCore\Contracts\Lessons\LessonProcessingAdmissionPort;
use AiCore\Contracts\Lessons\LessonSubjectAudiencePort;
use AiCore\Contracts\Lessons\LessonTimetableSlotPort;
use AiCore\Contracts\Lifecycle\ConsentCascadeAuthorityPort;
use AiCore\Contracts\Lifecycle\ContentTopicTombstonePort;
use AiCore\Contracts\Lifecycle\LearningExpiryProducerPort;
use AiCore\Contracts\Observations\HumanHandoffReceiverPort;
use AiCore\Contracts\Observations\ObservationDecisionAuthorityPort;
use AiCore\Contracts\Observations\ObservationSourceCustodyPort;
use AiCore\Contracts\ParentProgress\GuardianProgressAuthorityPort;
use AiCore\Contracts\Profiles\PedagogicalEvaluationGatePort;
use AiCore\Contracts\Profiles\PedagogicalReleaseAuthorityPort;
use AiCore\Contracts\Profiles\PedagogicalRuntimePinPort;
use DomainException;

/**
 * SYNTHETIC test witnesses for external azguard, agentools, chatom, knowkit, and billium
 * integration boundaries across P04 (I09, I11, I12, I15, I23).
 */
final class SyntheticP04DomainWitnesses implements
    CompleteSolutionPolicyPort,
    ConsentCascadeAuthorityPort,
    ContentTopicTombstonePort,
    GuardianProgressAuthorityPort,
    HumanHandoffReceiverPort,
    LearningExpiryProducerPort,
    LessonAssignmentSourcePort,
    LessonPackProducerPort,
    LessonProcessingAdmissionPort,
    LessonSubjectAudiencePort,
    LessonTimetableSlotPort,
    ObservationDecisionAuthorityPort,
    ObservationSourceCustodyPort,
    PedagogicalEvaluationGatePort,
    PedagogicalReleaseAuthorityPort,
    PedagogicalRuntimePinPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_AZGUARD_AGENTOOLS_CHATOM_KNOWKIT_BILLIUM_P04_STUB';

    public int $packReads = 0;

    public int $subjectReads = 0;

    public int $slotReads = 0;

    public int $assignmentReads = 0;

    public int $handoffSubmits = 0;

    public int $expiryIntentSubmits = 0;

    /** @var array<string, array<string, mixed>> */
    public array $lessonPacks = [];

    /** @var array<string, array<string, mixed>> */
    public array $subjectAudiences = [];

    /** @var array<string, array<string, mixed>> */
    public array $timetableSlots = [];

    /** @var array<string, array<string, mixed>> */
    public array $assignments = [];

    /** @var array<string, array<string, mixed>> */
    public array $admissions = [];

    /** @var array<string, array<string, mixed>> */
    public array $profileAuthorities = [];

    /** @var array<string, array<string, mixed>> */
    public array $evaluations = [];

    /** @var array<string, bool> */
    public array $boundaryAdmissions = [];

    /** @var array<string, array<string, mixed>> */
    public array $observationAuthorities = [];

    /** @var array<string, array<string, mixed>> */
    public array $sources = [];

    /** @var array<string, array<string, mixed>> */
    public array $handoffReceipts = [];

    /** @var array<string, array<string, mixed>> */
    public array $guardianAuthorities = [];

    /** @var array<string, array<string, mixed>> */
    public array $consentCeilings = [];

    /** @var array<string, array<string, mixed>> */
    public array $topicTombstones = [];

    /** @var array<string, array<string, mixed>> */
    public array $expiryNotices = [];

    /** @var array<string, array<string, mixed>> */
    public array $taskSettlements = [];

    public function assertModePermitted(string $mode, string $branch, ?string $schoolId): void
    {
        if (! in_array($mode, ['explain', 'guide', 'check', 'practice'], true)) {
            throw new DomainException('SOCRATIC_FLOOR_REJECTED_COMPLETE_SOLUTION_MODE:'.$mode);
        }
    }

    public function assertLessonBindingAdmitted(
        string $actorId,
        string $learnerId,
        ?string $schoolId,
        string $branch,
        string $purpose = 'ai.lesson_binding.prepare',
    ): array {
        $key = "{$learnerId}|".($schoolId ?? 'null')."|{$branch}";

        return $this->admissions[$key] ?? [
            'allowed' => true,
            'reason' => null,
            'admission_revision' => 1,
        ];
    }

    public function readLessonPack(
        string $actorId,
        string $learnerId,
        ?string $schoolId,
        string $classId,
        string $topicId,
        string $entryId,
        int $sectionIndex,
        int $requestedRevision,
    ): array {
        $this->packReads++;
        $key = "{$classId}|{$topicId}|{$entryId}|{$sectionIndex}";

        return $this->lessonPacks[$key] ?? [
            'status' => 'available',
            'reason' => null,
            'pack_id' => 'pack-'.$entryId,
            'topic_id' => $topicId,
            'entry_id' => $entryId,
            'section_index' => $sectionIndex,
            'material_revision' => $requestedRevision,
            'content_hash' => hash('sha256', "pack:{$topicId}:{$entryId}:{$sectionIndex}:r{$requestedRevision}"),
            'text' => "Учебный фрагмент по теме {$topicId} (раздел {$sectionIndex})",
            'observed_at' => '2026-10-15T08:00:00.000000Z',
        ];
    }

    public function observeSubjectAudience(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        string $lessonDate,
        ?string $expectedTeachingRevision = null,
    ): array {
        $this->subjectReads++;
        $key = "{$schoolId}|{$classSubjectId}|{$learnerId}|{$lessonDate}";
        $obs = $this->subjectAudiences[$key] ?? ($this->subjectAudiences["{$schoolId}|{$classSubjectId}"] ?? null);
        if ($obs === null) {
            return [
                'status' => 'not_found',
                'reason' => 'class_subject_not_found',
                'school_id' => $schoolId,
                'learner_id' => $learnerId,
                'class_subject_id' => $classSubjectId,
                'discipline_id' => null,
                'class_id' => null,
                'group_id' => null,
                'teacher_id' => null,
                'ai_enabled' => false,
                'teaching_revision' => 'none',
                'observed_at' => '2026-10-15T08:00:00.000000Z',
            ];
        }
        if ($expectedTeachingRevision !== null && ($obs['teaching_revision'] ?? '') !== $expectedTeachingRevision) {
            return array_merge($obs, ['status' => 'conflict', 'reason' => 'teaching_revision_drift']);
        }

        return $obs;
    }

    public function observeTimetableSlot(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        string $lessonDate,
        ?string $periodId = null,
        ?string $expectedScheduleRevision = null,
    ): array {
        $this->slotReads++;
        $key = "{$schoolId}|{$classSubjectId}|{$lessonDate}";
        $obs = $this->timetableSlots[$key] ?? null;
        if ($obs === null) {
            return [
                'status' => 'complete_empty',
                'reason' => 'no_slot_on_date',
                'school_id' => $schoolId,
                'class_subject_id' => $classSubjectId,
                'lesson_date' => $lessonDate,
                'period_id' => $periodId,
                'timetable_entry_id' => null,
                'planned_teacher_id' => null,
                'effective_teacher_id' => null,
                'starts_at' => null,
                'ends_at' => null,
                'valid_to_rule' => 'exclusive',
                'schedule_revision' => 'empty',
                'observed_at' => '2026-10-15T08:00:00.000000Z',
                'moved_to_date' => null,
                'moved_to_period_id' => null,
                'held' => false,
            ];
        }
        if ($expectedScheduleRevision !== null && ($obs['schedule_revision'] ?? '') !== $expectedScheduleRevision) {
            return array_merge($obs, ['status' => 'conflict', 'reason' => 'schedule_revision_drift']);
        }

        return $obs;
    }

    public function observeAssignmentSource(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $assignmentId,
        ?string $expectedAssignmentRevision = null,
    ): array {
        $this->assignmentReads++;
        $key = "{$schoolId}|{$assignmentId}|{$learnerId}";
        $obs = $this->assignments[$key] ?? ($this->assignments["{$schoolId}|{$assignmentId}"] ?? null);
        if ($obs === null) {
            return [
                'status' => 'not_found',
                'reason' => 'assignment_not_found',
                'school_id' => $schoolId,
                'assignment_id' => $assignmentId,
                'class_subject_id' => null,
                'class_id' => null,
                'group_id' => null,
                'topic_id' => null,
                'entry_id' => null,
                'assignment_revision' => 'none',
                'observed_at' => '2026-10-15T08:00:00.000000Z',
            ];
        }
        if ($expectedAssignmentRevision !== null && ($obs['assignment_revision'] ?? '') !== $expectedAssignmentRevision) {
            return array_merge($obs, ['status' => 'conflict', 'reason' => 'assignment_revision_drift']);
        }

        return $obs;
    }

    public function authorizeProfileAction(
        string $actorId,
        string $action,
        ?string $schoolId,
        string $profileId,
        string $version,
    ): array {
        $key = "{$actorId}|{$action}|".($schoolId ?? 'null');

        return $this->profileAuthorities[$key] ?? [
            'allowed' => true,
            'reason' => null,
            'actor_id' => $actorId,
            'role' => 'curriculum_releaser',
            'school_id' => $schoolId,
            'authority_revision' => 1,
        ];
    }

    public function verifyCandidateEvaluation(
        string $profileId,
        string $version,
        string $candidateDigest,
        string $compilerVersion,
        string $evaluationRef,
    ): array {
        return $this->evaluations[$evaluationRef] ?? [
            'passed' => true,
            'reason' => null,
            'evaluation_ref' => $evaluationRef,
            'candidate_digest' => $candidateDigest,
            'compiler_version' => $compilerVersion,
            'socratic_passed' => true,
            'crisis_boundary_passed' => true,
            'lifecycle_qualified' => true,
        ];
    }

    public function recordPin(SessionPin $pin, string $compiledDigest): void
    {
        $this->boundaryAdmissions[$pin->session->value] = true;
    }

    public function verifyBoundaryAdmission(
        string $sessionId,
        string $profileId,
        string $version,
        string $compiledDigest,
        UseBoundary $boundary,
    ): bool {
        return $this->boundaryAdmissions["{$sessionId}:{$boundary->value}"]
            ?? $this->boundaryAdmissions[$sessionId]
            ?? true;
    }

    public function authorizeObservationDecision(
        string $actorId,
        string $learnerId,
        string $contextKind,
        ?string $schoolId,
        string $action,
    ): array {
        $key = "{$actorId}|{$learnerId}|{$contextKind}|".($schoolId ?? 'null');

        return $this->observationAuthorities[$key] ?? [
            'allowed' => true,
            'reason' => null,
            'actor_id' => $actorId,
            'context_kind' => $contextKind === 'private' ? 'private' : 'school',
            'school_id' => $schoolId,
            'under_legal_hold' => false,
            'authority_revision' => 1,
        ];
    }

    public function inspectSourceState(
        string $sourceKind,
        string $sourceId,
        ?string $viewerId = null,
    ): array {
        $key = "{$sourceKind}:{$sourceId}";

        return $this->sources[$key] ?? [
            'status' => 'available',
            'source_id' => $sourceId,
            'source_kind' => $sourceKind === 'material' ? 'material' : 'message',
            'source_content_revision' => 'rev-1',
            'observed_at' => '2026-10-15T10:00:00.000000Z',
            'superseded_by_revision' => null,
        ];
    }

    public function submitHandoff(
        string $handoffKey,
        string $sessionId,
        string $contextKind,
        ?string $schoolId,
        string $recipientId,
        string $purpose,
        array $summary,
        string $confirmationDigest,
    ): array {
        $this->handoffSubmits++;
        if (isset($this->handoffReceipts[$handoffKey]['scripted_outcome'])) {
            $outcome = $this->handoffReceipts[$handoffKey]['scripted_outcome'];
            unset($this->handoffReceipts[$handoffKey]['scripted_outcome']);
            if ($outcome === 'delivery_unknown') {
                $this->handoffReceipts[$handoffKey] = [
                    'state' => 'receiver_persisted',
                    'receipt_id' => 'rcpt-'.$handoffKey,
                ];

                return ['outcome' => 'delivery_unknown', 'receipt_id' => null, 'reason' => 'timeout_after_accept'];
            }
            if ($outcome === 'rejected') {
                return ['outcome' => 'rejected', 'receipt_id' => null, 'reason' => 'recipient_unavailable'];
            }
        }

        $receiptId = 'rcpt-'.$handoffKey;
        $this->handoffReceipts[$handoffKey] = [
            'state' => 'receiver_persisted',
            'receipt_id' => $receiptId,
            'summary' => $summary,
            'confirmation_digest' => $confirmationDigest,
        ];

        return [
            'outcome' => 'receiver_persisted',
            'receipt_id' => $receiptId,
            'reason' => null,
        ];
    }

    public function queryHandoffStatus(string $handoffKey): array
    {
        return $this->handoffReceipts[$handoffKey] ?? [
            'state' => 'absent',
            'receipt_id' => null,
        ];
    }

    public function withdrawHandoff(string $handoffKey, string $reason): array
    {
        $receiptId = $this->handoffReceipts[$handoffKey]['receipt_id'] ?? ('rcpt-'.$handoffKey);
        $this->handoffReceipts[$handoffKey] = [
            'state' => 'withdrawn',
            'receipt_id' => $receiptId,
            'reason' => $reason,
        ];

        return ['withdrawn' => true, 'receipt_id' => $receiptId];
    }

    public function authorizeGuardianProgressRead(
        string $guardianId,
        string $childId,
        string $schoolId,
        string $purpose = 'ai.parent_progress.read',
    ): array {
        $key = "{$guardianId}|{$childId}|{$schoolId}";
        if (isset($this->guardianAuthorities[$key]) && is_callable($this->guardianAuthorities[$key])) {
            return ($this->guardianAuthorities[$key])();
        }

        return $this->guardianAuthorities[$key] ?? [
            'allowed' => false,
            'reason' => 'guardian_relationship_not_seeded',
            'visibility_revision' => 0,
            'personal_data_consent_granted' => false,
            'erasure_or_hold_blocked' => false,
        ];
    }

    public function verifyConsentCeilingAndHolds(
        string $studentId,
        ?string $schoolId,
        int $revocationRevision,
    ): array {
        $key = "{$studentId}|".($schoolId ?? 'null');

        return $this->consentCeilings[$key] ?? [
            'effective_state' => 'revoked',
            'current_consent_revision' => $revocationRevision,
            'under_legal_hold' => false,
            'human_tombstone_reviewed' => true,
        ];
    }

    public function verifyTopicDeletionTombstone(
        string $topicId,
        int $deletionRevision,
    ): array {
        return $this->topicTombstones[$topicId] ?? [
            'deleted' => true,
            'topic_id' => $topicId,
            'deletion_revision' => $deletionRevision,
            'replacement_topic_id' => null,
        ];
    }

    public function settleTaskReservationOnExpiry(
        string $taskId,
        string $decision,
    ): array {
        $status = $decision === 'capture' ? 'captured' : 'released';
        $this->taskSettlements[$taskId] = [
            'status' => $status,
            'settlement_ref' => "settle:{$taskId}:{$status}",
        ];

        return $this->taskSettlements[$taskId];
    }

    public function submitExpiryNotificationIntent(
        string $deliveryKey,
        string $studentId,
        int $expiryEpoch,
        array $recipientIds,
        int $visibilityRevision,
    ): array {
        $this->expiryIntentSubmits++;
        $intentId = $this->expiryNotices[$deliveryKey]['intent_id'] ?? ('ntf-intent-'.md5($deliveryKey));
        $this->expiryNotices[$deliveryKey] = [
            'state' => 'confirmed',
            'intent_id' => $intentId,
            'delivery_key' => $deliveryKey,
            'recipient_ids' => $recipientIds,
        ];

        return [
            'intent_id' => $intentId,
            'state' => 'confirmed',
            'delivery_key' => $deliveryKey,
        ];
    }

    public function queryExpiryNotificationStatus(string $deliveryKey): array
    {
        return $this->expiryNotices[$deliveryKey] ?? [
            'state' => 'absent',
            'intent_id' => null,
        ];
    }
}
