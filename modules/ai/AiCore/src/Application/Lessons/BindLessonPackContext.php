<?php

declare(strict_types=1);

namespace AiCore\Application\Lessons;

use AiCore\Contracts\Lessons\CompleteSolutionPolicyPort;
use AiCore\Contracts\Lessons\LessonAssignmentSourcePort;
use AiCore\Contracts\Lessons\LessonPackProducerPort;
use AiCore\Contracts\Lessons\LessonProcessingAdmissionPort;
use AiCore\Contracts\Lessons\LessonSubjectAudiencePort;
use AiCore\Domain\Lessons\LearningContext;
use AiCore\Domain\Lessons\LessonIntent;
use AiCore\Domain\Lessons\LessonSourceBinding;
use AiCore\Domain\Models\WireCommand;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Coordinates Lesson Pack, Subject/Audience, and Assignment bindings (I09 SB1, SB2, SB4, SB5, SB6).
 */
final readonly class BindLessonPackContext
{
    public function __construct(
        private LessonProcessingAdmissionPort $admission,
        private CompleteSolutionPolicyPort $completeSolutionPolicy,
        private LessonPackProducerPort $lessonPackProducer,
        private LessonSubjectAudiencePort $subjectAudience,
        private LessonAssignmentSourcePort $assignmentSource,
    ) {}

    /**
     * Prepare an owner-verified LessonSourceBinding for 'independent' or 'assignment' branch outside SQL transactions.
     *
     * @param  array<string, mixed>  $request
     */
    public function prepare(array $request): LessonSourceBinding
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Lesson Pack context binding requires owner observations outside a database transaction.');
        }

        $branch = (string) ($request['branch'] ?? 'independent');
        if (! in_array($branch, ['independent', 'assignment'], true)) {
            throw new InvalidArgumentException('BindLessonPackContext supports independent and assignment branches; use BindLessonTimetable for scheduled.');
        }

        $actorId = (string) ($request['actor_id'] ?? '');
        $learnerId = (string) ($request['learner_id'] ?? '');
        $schoolId = isset($request['school_id']) ? (string) $request['school_id'] : null;
        if ($actorId === '' || $learnerId === '' || $actorId !== $learnerId) {
            throw new AuthorizationException('LESSON_PACK_SELF_LEARNER_REQUIRED');
        }

        $goal = (string) ($request['goal'] ?? '');
        $mode = (string) ($request['mode'] ?? '');
        $intent = new LessonIntent($goal, $mode);

        // SB5: Enforce universal Socratic floor before any owner reads.
        $this->completeSolutionPolicy->assertModePermitted($intent->mode->value, $branch, $schoolId);

        // SB6: Enforce azguard processing/consent/deployment admission.
        $admitted = $this->admission->assertLessonBindingAdmitted($actorId, $learnerId, $schoolId, $branch, 'ai.lesson_pack.bind');
        if (! ($admitted['allowed'] ?? false)) {
            throw new AuthorizationException('LESSON_PACK_ADMISSION_DENIED:'.($admitted['reason'] ?? 'denied'));
        }

        $sectionIndex = (int) ($request['section_index'] ?? 0);
        $requestedRevision = (int) ($request['requested_material_revision'] ?? 1);
        if ($sectionIndex < 0 || $requestedRevision < 1) {
            throw new InvalidArgumentException('Material section_index must be >= 0 and requested_material_revision >= 1.');
        }

        if ($branch === 'independent') {
            $classId = (string) ($request['class_id'] ?? '');
            $topicId = (string) ($request['topic_id'] ?? '');
            $entryId = (string) ($request['entry_id'] ?? '');
            if ($classId === '' || $topicId === '' || $entryId === '') {
                throw new InvalidArgumentException('Independent lesson binding requires class_id, topic_id, and entry_id.');
            }

            $pack = $this->lessonPackProducer->readLessonPack(
                actorId: $actorId,
                learnerId: $learnerId,
                schoolId: $schoolId,
                classId: $classId,
                topicId: $topicId,
                entryId: $entryId,
                sectionIndex: $sectionIndex,
                requestedRevision: $requestedRevision,
            );
            $this->assertPackAvailable($pack, $requestedRevision);

            return new LessonSourceBinding(
                branch: 'independent',
                intent: $intent,
                learnerId: $learnerId,
                schoolId: $schoolId,
                classId: $classId,
                groupId: null,
                classSubjectId: null,
                disciplineId: isset($request['discipline_id']) ? (string) $request['discipline_id'] : null,
                teacherId: null,
                timetableEntryId: null,
                periodId: null,
                lessonDate: null,
                assignmentId: null,
                topicId: $topicId,
                entryId: $entryId,
                sectionIndex: $sectionIndex,
                materialRevision: (int) $pack['material_revision'],
                teachingRevision: null,
                scheduleRevision: null,
                assignmentRevision: null,
                admissionRevision: (int) ($admitted['admission_revision'] ?? 1),
                materialPassage: $pack,
                observedAt: [
                    'content' => (string) $pack['observed_at'],
                ],
            );
        }

        // Branch === 'assignment': requires SB4 (Journal assignment) + SB2 (School subject/audience) + SB1 (Content pack).
        // Never falls back to 'independent' if assignment or teaching is withdrawn, retargeted, or denied!
        $assignmentId = (string) ($request['assignment_id'] ?? '');
        $lessonDate = (string) ($request['lesson_date'] ?? date('Y-m-d'));
        if ($schoolId === null || $schoolId === '' || $assignmentId === '') {
            throw new InvalidArgumentException('Assignment lesson binding requires school_id and assignment_id.');
        }

        $assignment = $this->assignmentSource->observeAssignmentSource(
            actorId: $actorId,
            learnerId: $learnerId,
            schoolId: $schoolId,
            assignmentId: $assignmentId,
            expectedAssignmentRevision: isset($request['expected_assignment_revision']) ? (string) $request['expected_assignment_revision'] : null,
        );

        if (($assignment['status'] ?? 'not_found') !== 'available') {
            $reason = (string) ($assignment['reason'] ?? $assignment['status'] ?? 'assignment_unavailable');
            if (($assignment['status'] ?? '') === 'denied') {
                throw new AuthorizationException('LESSON_ASSIGNMENT_DENIED:'.$reason);
            }
            throw new DomainException('LESSON_ASSIGNMENT_UNAVAILABLE_NO_FALLBACK:'.$reason);
        }

        $classSubjectId = (string) ($assignment['class_subject_id'] ?? '');
        $teaching = $this->subjectAudience->observeSubjectAudience(
            actorId: $actorId,
            learnerId: $learnerId,
            schoolId: $schoolId,
            classSubjectId: $classSubjectId,
            lessonDate: $lessonDate,
            expectedTeachingRevision: isset($request['expected_teaching_revision']) ? (string) $request['expected_teaching_revision'] : null,
        );

        if (($teaching['status'] ?? 'not_found') !== 'available') {
            $reason = (string) ($teaching['reason'] ?? $teaching['status'] ?? 'teaching_unavailable');
            if (($teaching['status'] ?? '') === 'denied') {
                throw new AuthorizationException('LESSON_SUBJECT_AUDIENCE_DENIED:'.$reason);
            }
            throw new DomainException('LESSON_SUBJECT_AUDIENCE_CONFLICT_NO_FALLBACK:'.$reason);
        }

        $resolvedClassId = (string) ($teaching['class_id'] ?? '');
        if ($assignment['class_id'] !== null && $assignment['class_id'] !== $resolvedClassId) {
            throw new DomainException('LESSON_ASSIGNMENT_CLASS_MISMATCH_NO_FALLBACK');
        }
        if ($assignment['group_id'] !== null && $assignment['group_id'] !== ($teaching['group_id'] ?? null)) {
            throw new DomainException('LESSON_ASSIGNMENT_GROUP_MISMATCH_NO_FALLBACK');
        }

        $topicId = (string) ($assignment['topic_id'] ?? $request['topic_id'] ?? '');
        $entryId = (string) ($assignment['entry_id'] ?? $request['entry_id'] ?? '');
        if ($topicId === '' || $entryId === '') {
            throw new DomainException('LESSON_ASSIGNMENT_MATERIAL_REF_MISSING');
        }

        $pack = $this->lessonPackProducer->readLessonPack(
            actorId: $actorId,
            learnerId: $learnerId,
            schoolId: $schoolId,
            classId: $resolvedClassId,
            topicId: $topicId,
            entryId: $entryId,
            sectionIndex: $sectionIndex,
            requestedRevision: $requestedRevision,
        );
        $this->assertPackAvailable($pack, $requestedRevision);

        return new LessonSourceBinding(
            branch: 'assignment',
            intent: $intent,
            learnerId: $learnerId,
            schoolId: $schoolId,
            classId: $resolvedClassId,
            groupId: $teaching['group_id'] ?? null,
            classSubjectId: $classSubjectId,
            disciplineId: $teaching['discipline_id'] ?? null,
            teacherId: $teaching['teacher_id'] ?? null,
            timetableEntryId: null,
            periodId: null,
            lessonDate: $lessonDate,
            assignmentId: $assignmentId,
            topicId: $topicId,
            entryId: $entryId,
            sectionIndex: $sectionIndex,
            materialRevision: (int) $pack['material_revision'],
            teachingRevision: (string) $teaching['teaching_revision'],
            scheduleRevision: null,
            assignmentRevision: (string) $assignment['assignment_revision'],
            admissionRevision: (int) ($admitted['admission_revision'] ?? 1),
            materialPassage: $pack,
            observedAt: [
                'assignment' => (string) $assignment['observed_at'],
                'teaching' => (string) $teaching['observed_at'],
                'content' => (string) $pack['observed_at'],
            ],
        );
    }

    /**
     * Persist an idempotent lesson pack binding onto an active AiSession on PG16.
     *
     * @param  array<string, mixed>  $request
     * @return array{replayed: bool, session_id: string, learning_context_revision: int, binding: array<string, mixed>}
     */
    public function bindToSession(string $sessionId, string $operationId, int $expectedSessionRevision, array $request): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('bindToSession requires owner observations outside an open SQL transaction.');
        }

        $canonicalInput = $request;
        ksort($canonicalInput);
        $requestHash = hash('sha256', (string) json_encode([
            'session_id' => $sessionId,
            'expected_session_revision' => $expectedSessionRevision,
            'request' => $canonicalInput,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $existingCommand = WireCommand::findOutcome('ai.lesson_pack', $operationId);

        if ($existingCommand !== null) {
            if (! hash_equals((string) $existingCommand->input_hash, $requestHash)) {
                throw new LogicException('IDEMPOTENCY_CONFLICT');
            }
            /** @var array<string, mixed> $saved */
            $saved = json_decode((string) $existingCommand->response_body, true, 512, JSON_THROW_ON_ERROR);
            $saved['replayed'] = true;

            return $saved;
        }

        $binding = $this->prepare($request);
        $context = new LearningContext(
            intent: $binding->intent,
            checkpoint: isset($request['checkpoint']) ? (string) $request['checkpoint'] : null,
            nextStep: isset($request['next_step']) ? (string) $request['next_step'] : null,
        );

        return DB::transaction(function () use ($sessionId, $operationId, $expectedSessionRevision, $requestHash, $binding, $context): array {
            $cmd = WireCommand::findOutcome('ai.lesson_pack', $operationId, true);

            if ($cmd !== null) {
                if (! hash_equals((string) $cmd->input_hash, $requestHash)) {
                    throw new LogicException('IDEMPOTENCY_CONFLICT');
                }
                /** @var array<string, mixed> $saved */
                $saved = json_decode((string) $cmd->response_body, true, 512, JSON_THROW_ON_ERROR);
                $saved['replayed'] = true;

                return $saved;
            }

            $session = AiSession::query()->whereKey($sessionId)->lockForUpdate()->firstOrFail();
            if ($session->status !== AiSessionStatus::Active || $session->closure_operation_id !== null) {
                throw new LogicException('Lesson binding requires an active session.');
            }
            if ($session->student_id !== $binding->learnerId || $session->school_id !== $binding->schoolId) {
                throw new AuthorizationException('LESSON_BINDING_SESSION_SCOPE_MISMATCH');
            }
            if ($session->learning_context_revision !== $expectedSessionRevision) {
                throw new LogicException('SESSION_LEARNING_CONTEXT_REVISION_CONFLICT');
            }

            $nextRevision = $expectedSessionRevision + 1;
            if ($session->learning_context === null) {
                $session->forceFill([
                    'class_id' => $binding->classId,
                    'discipline_id' => $binding->disciplineId ?? $session->discipline_id,
                    'kb_topic_id' => $binding->topicId,
                    'cnt_module_id' => $binding->entryId,
                ])->save();
            }
            $session->forceFill([
                'learning_context' => $context->toArray(),
                'learning_context_revision' => $nextRevision,
            ])->save();

            $response = [
                'replayed' => false,
                'session_id' => (string) $session->id,
                'learning_context_revision' => $nextRevision,
                'binding' => $binding->toArray(),
            ];

            WireCommand::recordOutcome(
                callerService: 'ai.lesson_pack',
                operationId: $operationId,
                inputHash: $requestHash,
                authorizationBinding: 'lesson_pack:'.$binding->schoolId.':'.$binding->learnerId,
                responseBody: $response,
            );

            return $response;
        });
    }

    /**
     * @param  array<string, mixed>  $pack
     */
    private function assertPackAvailable(array $pack, int $requestedRevision): void
    {
        if (($pack['status'] ?? 'not_found') !== 'available') {
            $reason = (string) ($pack['reason'] ?? $pack['status'] ?? 'pack_unavailable');
            if (($pack['status'] ?? '') === 'denied') {
                throw new AuthorizationException('LESSON_PACK_MATERIAL_DENIED:'.$reason);
            }
            throw new DomainException('LESSON_PACK_MATERIAL_UNAVAILABLE:'.$reason);
        }
        if ((int) ($pack['material_revision'] ?? 0) !== $requestedRevision) {
            throw new DomainException('LESSON_PACK_MATERIAL_REVISION_DRIFT');
        }
    }
}
